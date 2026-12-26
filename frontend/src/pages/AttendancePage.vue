<template>
  <Tabs as="main" :model-value="isTeacher ? 'student' : activeTab" :class="['att-page', appShell ? pageShell : 'at-page', 'tw:block']" @update:model-value="switchTab">
    <PageHeader
      title="出缺勤管理"
      :context="isTeacher ? '查看今日堂次並完成點名，也可補登過去堂次。' : '追蹤學生到班狀態、點名核課與補登過往堂次。'"
      data-guide="attendance-header"
    >
      <template #actions>
        <Button ref="refreshButton" v-if="isTeacher || activeTab === 'student'" type="button" variant="outline" :class="control.page" @click="refreshAll">
          <RefreshCw aria-hidden="true" />重新整理
        </Button>
        <TabsList v-if="!isTeacher" aria-label="出缺勤工作區" class="tw:h-auto">
          <TabsTrigger value="student" class="tw:min-h-11 tw:text-tpl-body">學生點名</TabsTrigger>
          <TabsTrigger value="teacher" class="tw:min-h-11 tw:text-tpl-body">老師打卡</TabsTrigger>
        </TabsList>
      </template>
    </PageHeader>
    <SuccessorLeaveBlockers :blockers="leaveBlockers" :date="leaveBlockerDate" @navigate="emit('navigate-context', $event)" />
    <ConfirmDialogHost @close-auto-focus="onStatusConfirmClosed" />
    <TeacherCorrectionRequests v-if="isDirectorOrAdmin" :campus-id="props.branchId" @decided="onCorrectionDecided" />

    <!-- ═══ Teacher Attendance Tab ═══ -->
    <TabsContent v-if="!isTeacher && activeTab === 'teacher'" value="teacher" tabindex="0">
      <SectionCard title="課表異常待處理" :count="teacherAnomalies.length || null">
        <div class="tw:px-5 tw:pb-4">
          <p v-if="!branchId" role="status">請先選擇分校。</p>
          <p v-else-if="teacherLoading" role="status">載入中…</p>
          <div v-else-if="teacherRecordsError" class="tw:grid tw:justify-items-start tw:gap-2">
            <p role="alert">無法載入老師打卡紀錄。</p>
            <Button type="button" variant="outline" :class="control.row" @click="fetchTeacherRecords">重新載入</Button>
          </div>
          <p v-else-if="!teacherAnomalies.length" role="status">{{ teacherDayLabel }}無課表異常</p>
          <ul v-else class="tw:m-0 tw:grid tw:list-none tw:gap-2 tw:p-0">
            <li v-for="r in teacherAnomalies" :key="r.teacher_id" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:pb-2 tw:last:border-0">
              <div class="tw:grid tw:min-w-0 tw:flex-1 tw:justify-items-start tw:gap-1 tw:wrap-anywhere">
                <strong>{{ r.teacher_name }}</strong>
                <span class="tw:text-tpl-caption tw:text-tpl-secondary">第一堂 {{ r.first_class ?? '—' }} · 刷卡 {{ r.sign_in ?? '—' }}</span>
                <StatusBadge :tone="teacherRecordTones[r.status] || 'neutral'">{{ r.status === 'late' ? `遲到 ${r.late_minutes} 分` : teacherStatusLabel(r.status) }}</StatusBadge>
              </div>
              <Button v-if="r.record" type="button" variant="outline" :class="control.row" :disabled="teacherAdjustBlocked" :data-punch-adjust="'anomaly-' + r.record.id" @click="openAdjust(r.record, $event.currentTarget)">補卡</Button>
              <Button v-else-if="r.sign_in || r.status === 'late'" type="button" variant="outline" :class="control.row" @click="showPunchHistory">查看紀錄</Button>
            </li>
          </ul>
        </div>
      </SectionCard>
      <SectionCard v-if="!teacherLoading && (teacherUnclosedError || teacherUnclosed.length)" title="需要補卡的未簽退" :count="teacherUnclosed.length || null" class="tw:mt-3">
        <div class="tw:px-5 tw:pb-4">
          <template v-if="teacherUnclosedError">
            <p role="alert">無法載入未簽退紀錄。</p>
            <Button type="button" variant="outline" :class="control.row" @click="fetchTeacherRecords">重新載入</Button>
          </template>
          <template v-else>
            <p class="tw:text-tpl-caption tw:text-tpl-secondary">截止時間前未簽退的老師，請確認後補卡。</p>
            <ul class="tw:m-0 tw:grid tw:list-none tw:gap-2 tw:p-0">
              <li v-for="u in teacherUnclosed" :key="u.id ?? u.teacher_id" class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                <div class="tw:grid tw:min-w-0 tw:wrap-anywhere"><strong>{{ u.teacher_name }}</strong><span>簽到 {{ u.sign_in_dt?.slice(11, 16) }}</span></div>
                <Button type="button" variant="outline" :class="control.row" :disabled="teacherAdjustBlocked" :data-punch-adjust="'unclosed-' + u.id" @click="openAdjust(u, $event.currentTarget)">補卡</Button>
              </li>
            </ul>
          </template>
        </div>
      </SectionCard>

      <details :class="disclosureCard">
        <AttendanceDisclosureSummary :title="`查看${teacherDayLabel}打卡摘要`">
          <template v-if="branchId && !teacherRecordsError && !teacherLoading">到班 {{ teacherStats.total }} · 行政出勤 {{ teacherOnDuty.length }} · 缺卡 {{ teacherStats.missed }}</template>
        </AttendanceDisclosureSummary>
        <p v-if="!branchId" role="status">請先選擇分校。</p>
        <p v-else-if="teacherLoading" role="status">載入中…</p>
        <p v-else-if="teacherRecordsError" role="status">打卡摘要暫時無法載入。</p>
        <StatStrip v-else class="tw:m-3.5" aria-label="老師打卡摘要">
          <StatItem :label="teacherDayLabel + '到班'" :value="teacherStats.total" tone="success" />
          <StatItem label="行政出勤" :value="teacherOnDuty.length" tone="neutral" />
          <StatItem label="遲到" :value="teacherStats.late" tone="warning" />
          <StatItem label="有課未刷卡" :value="teacherStats.missed" tone="danger" />
        </StatStrip>
        <div v-if="!teacherLoading && teacherOnDuty.length" class="tw:mx-4 tw:mb-4 tw:grid tw:min-w-0 tw:gap-2">
          <p class="tw:text-tpl-caption tw:text-tpl-secondary">行政出勤（{{ teacherOnDuty.length }} 人，無排課，自動記錄）</p>
          <ul aria-label="行政出勤名單" class="tw:m-0 tw:grid tw:list-none tw:gap-1 tw:p-0">
            <li v-for="r in teacherOnDuty" :key="r.teacher_id" class="tw:grid tw:grid-cols-[minmax(0,1fr)_auto] tw:items-baseline tw:gap-3 tw:text-tpl-body">
              <span class="tw:min-w-0 tw:wrap-anywhere">{{ r.teacher_name }}</span>
              <span v-if="r.sign_in" class="tw:tabular-nums">{{ r.sign_in }}</span>
              <span v-else class="tw:col-span-full tw:wrap-anywhere tw:text-tpl-caption tw:text-tpl-secondary">{{ r.note || '簽到時間未提供' }}</span>
            </li>
          </ul>
        </div>
      </details>

      <details class="att-records-disclosure" :class="disclosureCard">
        <AttendanceDisclosureSummary title="查看月出勤表">每天上下班、工時、只刷一次</AttendanceDisclosureSummary>
        <div class="card att-checkin-card">
          <TeacherMonthlyAttendance ref="teacherMonth" :campus-id="props.branchId" :can-close="isDirectorOrAdmin" />
        </div>
      </details>

      <details ref="punchHistory" class="att-records-disclosure" :class="disclosureCard" data-guide="teacher-punch-history">
        <AttendanceDisclosureSummary title="查看完整打卡紀錄與匯出">
          {{ teacherDate }}<template v-if="branchId && !teacherLoading && !teacherRecordsError"> · {{ teacherRecordTotal }} 筆</template>
        </AttendanceDisclosureSummary>
        <SectionCard title="老師打卡紀錄">
          <div class="tw:grid tw:min-w-0 tw:gap-4 tw:px-4 tw:pb-4 tw:lg:flex tw:lg:flex-wrap tw:md:px-5">
            <div class="tw:grid tw:min-w-0 tw:grid-cols-[minmax(0,1fr)_auto] tw:items-end tw:gap-2">
              <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">查詢日期
                <input type="date" v-model="teacherDate" aria-label="查詢老師打卡日期" class="tw:w-full tw:min-w-0 tw:text-tpl-body" @change="fetchTeacherRecords" />
              </label>
              <Button type="button" variant="outline" :class="[control.row, 'tw:hover:bg-muted tw:hover:text-foreground']" title="匯出 CSV" :disabled="!branchId" @click="exportTeacherCsv">匯出 CSV</Button>
            </div>
            <div class="tw:grid tw:min-w-0 tw:grid-cols-[minmax(0,1fr)_auto] tw:items-end tw:gap-2">
              <label class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">匯出月份
                <input type="month" v-model="exportMonthRef" aria-label="選擇匯出月份" class="tw:w-full tw:min-w-0 tw:text-tpl-body" />
              </label>
              <Button type="button" variant="outline" :class="[control.row, 'tw:hover:bg-muted tw:hover:text-foreground']" :disabled="!branchId || exportMonthLoading" @click="exportTeacherMonthly" title="匯出老師月度出缺勤 XLSX">
                {{ exportMonthLoading ? '匯出中…' : '匯出月報' }}
              </Button>
            </div>
          </div>
          <p v-if="!branchId" role="status">請先選擇分校。</p>
          <p v-else-if="teacherLoading" class="att-empty enterprise-empty enterprise-loading" role="status" aria-live="polite">載入中…</p>
          <p v-else-if="teacherRecordsError" role="status">所選日期的打卡紀錄暫時無法載入。</p>
          <p v-else-if="teacherRecords.length === 0" class="att-empty enterprise-empty" role="status">所選日期無老師打卡紀錄</p>
          <table v-else ref="teacherHistoryTable" :class="[dataTable.table, dataTable.stackTable, 'tw:w-full tw:border-collapse tw:wrap-anywhere']" aria-label="老師打卡紀錄">
            <thead :class="dataTable.stackHead">
              <tr>
                <th scope="col" :class="dataTable.head">老師</th>
                <th scope="col" :class="dataTable.head">簽到</th>
                <th scope="col" :class="dataTable.head">簽退</th>
                <th scope="col" :class="dataTable.head">狀態</th>
                <th scope="col" :class="dataTable.head">修正原因</th>
                <th scope="col" :class="dataTable.numHead">操作</th>
              </tr>
            </thead>
            <tbody :class="dataTable.stackBody">
              <tr v-for="r in teacherRecords" :key="r.id" tabindex="-1" :class="dataTable.stackRow">
                <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:font-semibold tw:lg:min-w-28']">{{ r.teacher_name }}</td>
                <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">簽到</span><span :class="dataTable.fact">{{ r.sign_in_dt?.slice(11, 16) ?? '—' }}</span></td>
                <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">簽退</span>
                  <span v-if="r.sign_out_dt" :class="dataTable.fact">{{ r.sign_out_dt.slice(11, 16) }}</span>
                  <StatusBadge v-else tone="warning">未簽退</StatusBadge>
                </td>
                <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">狀態</span>
                  <div class="tw:flex tw:flex-wrap tw:gap-1">
                    <StatusBadge :tone="teacherRecordTones[r.status] || 'neutral'">{{ teacherStatusLabel(r.status) }}</StatusBadge>
                    <StatusBadge v-if="r.latest_adjustment && r.status !== 'adjusted'">已補卡</StatusBadge>
                  </div>
                </td>
                <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">修正原因</span>{{ r.latest_adjustment?.adjust_reason || '—' }}</td>
                <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:text-right']">
                  <Button type="button" variant="outline" :class="control.row" :disabled="teacherAdjustBlocked" :data-punch-adjust="'history-' + r.id" @click="openAdjust(r, $event.currentTarget)">補卡</Button>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-if="teacherNextPage" class="tw:grid tw:justify-items-start tw:gap-2 tw:p-4">
            <p role="status" class="tw:text-tpl-caption tw:text-tpl-secondary">已顯示 {{ teacherRecords.length }} / {{ teacherRecordTotal }} 筆</p>
            <p v-if="teacherMoreError" role="alert">無法載入後續打卡紀錄。</p>
            <Button type="button" variant="outline" :class="control.row" :aria-disabled="teacherMoreLoading" @click="loadMoreTeacherRecords">
              {{ teacherMoreLoading ? '載入中…' : (teacherMoreError ? '重新載入更多紀錄' : '載入更多打卡紀錄') }}
            </Button>
          </div>
          <div v-else-if="branchId && !teacherLoading && !teacherRecordsError && teacherHistoryChanged" class="tw:grid tw:justify-items-start tw:gap-2 tw:p-4">
            <p role="status">打卡紀錄已變更，請重新載入完整清單。</p>
            <Button type="button" variant="outline" :class="control.row" @click="fetchTeacherRecords">重新載入打卡紀錄</Button>
          </div>
        </SectionCard>
      </details>

      <!-- Adjust Modal -->
      <TeacherAdjustModal
        :visible="adjustModal.visible"
        :record="adjustModal.record"
        @close="adjustModal.visible = false"
        @submitted="onAdjustSubmitted"
      />
    </TabsContent>

    <!-- ═══ Student Attendance Tab（原有內容） ═══ -->
    <component
      :is="isTeacher ? 'section' : TabsContent"
      v-if="activeTab === 'student' || isTeacher"
      v-bind="isTeacher ? { role: 'region', 'aria-labelledby': 'attendance-student-panel-title' } : { value: 'student' }"
      tabindex="0"
    >

    <h2 id="attendance-student-panel-title" class="sr-only">學生點名</h2>

    <!-- Teacher first-run summary: one decision, one next action. -->
    <SectionCard v-if="isTeacher" title="先完成今日點名">
      <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:px-5 tw:pb-4">
        <p v-if="pendingLoading" role="status">正在整理今天的課表…</p>
        <template v-else-if="pendingLoadError">
          <p role="alert">{{ pendingLoadError }}</p>
          <Button type="button" variant="outline" :class="control.row" @click="fetchPendingSessions">重新載入待點名堂次</Button>
        </template>
        <template v-if="!pendingLoading && pendingSessions.length">
          <p>還有 <strong>{{ pendingSessions.length }}</strong> 堂待處理。</p>
          <Button type="button" :class="control.row" @click="focusPendingList">開始點名</Button>
        </template>
        <p v-else-if="!pendingLoading && reviewSessions.length">還有 {{ reviewSessions.length }} 堂需主任核對科目。</p>
        <template v-else-if="!pendingLoading && !pendingLoadError">
          <template v-if="makeupHint">
            <p>{{ makeupHint }}</p>
            <Button type="button" :class="control.row" @click="focusMakeupList">查看待補點名</Button>
          </template>
          <template v-else>
            <p>今日沒有待點名堂次。</p>
            <Button type="button" :class="control.row" data-test="btn-snapshot-learning" @click="goToLearningRecords">下一步：填寫課堂評量</Button>
          </template>
        </template>
      </div>
    </SectionCard>

    <!-- Stats Summary -->
    <details v-else :class="disclosureCard">
      <AttendanceDisclosureSummary :title="`查看${recordRange}點名摘要`">
        <template v-if="recordsNotice">{{ recordsNotice }}</template>
        <template v-else>已點名 {{ markedSessionsCount }} 堂</template>
      </AttendanceDisclosureSummary>
      <StatStrip v-if="!recordsNotice" class="tw:m-3.5" :aria-label="`${recordRange}出缺勤摘要`">
        <StatItem label="已點名" :value="markedSessionsCount" :sub="recordRange === '今日' && !pendingLoading && !pendingLoadError ? `今日課表 ${todaySessionTotal} 堂` : recordRange" tone="neutral" />
        <StatItem label="到班" :value="stats.present" tone="success" />
        <StatItem label="遲到" :value="stats.late" tone="warning" />
        <StatItem label="缺席／請假" :value="stats.absent + stats.excused" tone="danger" />
      </StatStrip>
    </details>

    <div v-if="fetchError" class="att-msg error" role="alert" aria-live="assertive" style="margin-bottom:12px">{{ fetchError }}</div>

    <!-- Unified Check-in Panel -->
    <SectionCard :title="searchingToday ? '今日課堂' : '今日待點名堂次'" :count="searchingToday ? matchesToday : pendingSessions.length || null" data-guide="attendance-pending-list" tabindex="-1" class="tw:overflow-visible tw:has-[.searchable-select.open]:relative tw:has-[.searchable-select.open]:z-10 tw:px-4 tw:pb-5 tw:md:px-5 tw:[&>header]:px-0">
      <template v-if="findToday || pendingSessions.length || reviewSessions.length || sessionStatusRows.length" #actions>
        <Button
          ref="findTodayButton" type="button" variant="outline" :class="control.row"
          :aria-expanded="findToday" :aria-controls="findToday ? 'att-find-today' : undefined" @click="toggleTodaySearch"
        >
          <Search aria-hidden="true" />{{ findToday ? '收起' : '找課' }}
        </Button>
      </template>
      <div id="att-find-today" v-if="findToday" class="tw:mb-3 tw:grid tw:min-w-0 tw:gap-2">
        <Input
          ref="findTodayField" v-model="todayQuery" type="search" autocomplete="off" maxlength="64"
          class="tw:h-12 tw:min-w-0 tw:text-tpl-body tw:md:text-tpl-body"
          aria-label="搜尋今日課堂" placeholder="學生、科目、老師或時段"
          @keydown.esc="!$event.isComposing && toggleTodaySearch()"
        />
        <div v-if="searchingToday && !pendingLoading" role="status" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:tabular-nums">
          <template v-if="matchesToday">
            <strong>待點名 {{ visiblePending.length }}</strong>
            <span>待核對 {{ visibleReview.length }}</span>
            <span>已標記 {{ visibleMarked.length }}</span>
          </template>
          <template v-else-if="!pendingLoadError">
            <strong>今日清單查無符合的課</strong>
            <Button type="button" variant="outline" :class="control.row" @click="fetchPendingSessions">
              <RefreshCw aria-hidden="true" />重新讀取課表
            </Button>
          </template>
        </div>
      </div>
      <p class="tw:mb-3 tw:text-tpl-caption tw:text-tpl-secondary" role="status">
        <template v-if="visiblePending.some(row => !canMarkPresent(row))">遲到、請假和缺席請逐堂送出。「全部到班」會略過這些課。</template>
        <template v-else>{{ isTeacher
          ? '你今天尚未點名的堂次。只有到班和遲到會扣堂。'
          : '這份清單含今天尚未開始的課。點名後到班/遲到會自動扣堂。' }}</template>
      </p>
      <template v-if="pendingLoadError">
        <div v-if="!isTeacher" class="tw:grid tw:justify-items-start tw:gap-2">
          <p role="alert">{{ pendingLoadError }}</p>
          <Button type="button" variant="outline" :class="control.row" @click="fetchPendingSessions">重新載入待點名堂次</Button>
        </div>
      </template>
      <div v-if="!isTeacher && !branchId" class="att-empty enterprise-empty">請先選擇分校</div>
      <div v-else-if="pendingLoading" class="att-empty enterprise-empty enterprise-loading" role="status" aria-live="polite">載入中…</div>
      <div v-else-if="!searchingToday && !pendingLoadError && !reviewSessions.length && pendingSessions.length === 0" class="tw:my-2 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-2xl tw:bg-muted tw:p-4" role="status" data-test="attendance-next-action">
        <template v-if="makeupHint">
          <strong>{{ makeupHint }}</strong>
          <Button v-if="!isTeacher" type="button" :class="control.row" @click="focusMakeupList">查看待補點名<ArrowRight aria-hidden="true" /></Button>
        </template>
        <template v-else>
          <div class="tw:flex tw:min-w-0 tw:items-start tw:gap-3">
            <CircleCheck aria-hidden="true" class="tw:mt-0.5 tw:size-6 tw:shrink-0 tw:text-[var(--ds-success-text)]" />
            <div>
              <strong class="tw:text-tpl-body">目前清單沒有今天待點名的課</strong>
              <p class="tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">{{ isTeacher ? '可前往填寫課堂評量與進度。' : '可前往學習評量審核。' }}</p>
            </div>
          </div>
          <Button type="button" :class="control.row" @click="goToLearningRecords">
            {{ isTeacher ? '前往填寫評量' : '前往評量審核' }}<ArrowRight aria-hidden="true" />
          </Button>
        </template>
      </div>
      <template v-else-if="visiblePending.length">
        <SelectionBar class="att-batch-bar tw:mb-3 tw:rounded-xl" label="待點名堂次勾選">
          <label class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2">
            <input type="checkbox" :checked="selection.all" :indeterminate.prop="selection.mixed" :disabled="selection.empty" @change="selection.toggleAll($event.target.checked)" />
            {{ searchingToday ? '全選結果' : '全選' }}
          </label>
          <span class="tw:ml-2 tw:text-tpl-caption tw:text-tpl-secondary" role="status">{{ selection.count ? `已選 ${selection.count} 堂` : '' }}</span>
          <template #actions>
            <Button ref="queueBatchButton" v-if="selection.count > 0" type="button" :class="control.row" v-bind="batchButtonAttrs" @click="submitSelectedSessions">
              {{ batchButtonLabel || `全部到班（${selection.count}）` }}
            </Button>
            <span v-if="selection.count > 0 && !searchingToday" class="tw:text-tpl-caption tw:text-tpl-secondary">
              或逐列選擇其他狀態
            </span>
          </template>
        </SelectionBar>

        <!-- Desktop table (hidden on mobile) -->
        <div class="att-table-scroll att-desktop-only">
          <table>
            <thead>
              <tr>
                <th style="width:36px"></th>
                <th>時段</th>
                <th>學生</th>
                <th>科目</th>
                <th>老師</th>
                <th>狀態</th>
                <th style="text-align:right">操作</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in visiblePending" :key="s.class_session_id" :class="{ 'att-row-selected': selection.has(s.class_session_id) }">
                <td>
                  <input
                    type="checkbox"
                    :checked="selection.has(s.class_session_id)"
                    :disabled="!canMarkPresent(s)"
                    :aria-label="'選取' + (s.student_name || '未命名學生') + ' ' + s.start_time + '–' + s.end_time + (s.subject_name ? ' ' + s.subject_name : '') + ' 的點名堂次'"
                    @change="selection.toggle(s.class_session_id)"
                  />
                </td>
                <td class="att-time-range">{{ s.start_time }}–{{ s.end_time }}</td>
                <td>
                  <span class="att-person-name">{{ s.student_name || '—' }}</span>
                  <StatusBadge
                    v-if="getSessionDiscrepancy(s.class_session_id)"
                    class="tw:ms-1 tw:align-middle"
                    :tone="discrepancyTones[getSessionDiscrepancy(s.class_session_id).status] || 'neutral'"
                  >{{ discrepancyBadgeLabel(getSessionDiscrepancy(s.class_session_id)) }}</StatusBadge>
                </td>
                <td>{{ s.subject_name || '—' }}</td>
                <td>{{ s.teacher_name || '—' }}</td>
                <td>
                  <PendingAttendanceStatus
                    class="tw:flex tw:flex-wrap tw:gap-1"
                    :student="s.student_name"
                    :options="statusOptions"
                    :selected="pendingMarkTouched[s.class_session_id] ? pendingMarkStatus[s.class_session_id] : undefined"
                    @choose="setStatus(s.class_session_id, $event)"
                  />
                </td>
                <td style="text-align:right">
                  <div class="tw:flex tw:flex-row tw:flex-nowrap tw:justify-end tw:gap-1">
                    <Button
                      :class="control.row"
                      type="button"
                      :disabled="marking(s.class_session_id)"
                      @click="submitPendingMark(s, $event.currentTarget)"
                    >
                      {{ pendingMarkSubmitting[s.class_session_id] ? '送出中…' : '點名' }}
                    </Button>
                    <Button
                      class="tw:size-11 tw:p-0"
                      :disabled="pendingReportWrites.has(reportWriteKey(s.class_session_id))"
                      :variant="getSessionDiscrepancy(s.class_session_id) ? 'secondary' : 'outline'"
                      type="button"
                      @click="openReportModalForSession(s, $event)"
                      :title="getSessionDiscrepancy(s.class_session_id) ? '已回報 — 點此查看' : '回報出入：課表與實際不符？點此回報'"
                      :aria-label="getSessionDiscrepancy(s.class_session_id) ? '已回報，查看出入回報' : '回報出入'"
                    >
                      <Flag aria-hidden="true" />
                    </Button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Mobile cards (hidden on desktop) -->
        <div class="att-mobile-only att-cards tw:flex-col tw:gap-3" :class="{ 'tw:pb-20': selection.count > 0 }">
          <div
            v-for="s in visiblePending" :key="'m-' + s.class_session_id"
            class="att-card tw:min-w-0 tw:rounded-lg tw:border tw:p-3"
            :class="selection.has(s.class_session_id) ? 'tw:border-primary tw:bg-primary/5' : 'tw:border-border tw:bg-card'"
          >
            <label class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-start tw:gap-3">
              <input
                type="checkbox"
                :checked="selection.has(s.class_session_id)"
                :disabled="!canMarkPresent(s)"
                :aria-label="'選取' + (s.student_name || '未命名學生') + ' ' + s.start_time + '–' + s.end_time + (s.subject_name ? ' ' + s.subject_name : '') + ' 的點名堂次'"
                @change="selection.toggle(s.class_session_id)"
                class="tw:mt-1 tw:size-5 tw:shrink-0 tw:accent-primary"
              />
              <span class="tw:min-w-0 tw:flex-1">
                <span class="att-card-student tw:block tw:text-tpl-body tw:font-semibold tw:wrap-anywhere">
                  {{ s.student_name || '—' }}
                  <StatusBadge
                    v-if="getSessionDiscrepancy(s.class_session_id)"
                    class="tw:ms-1 tw:align-middle"
                    :tone="discrepancyTones[getSessionDiscrepancy(s.class_session_id).status] || 'neutral'"
                  >{{ discrepancyBadgeLabel(getSessionDiscrepancy(s.class_session_id)) }}</StatusBadge>
                </span>
                <span class="tw:mt-1 tw:flex tw:flex-wrap tw:gap-x-2 tw:gap-y-1 tw:text-tpl-caption tw:text-tpl-secondary">
                  <span class="tw:font-semibold tw:tabular-nums">{{ s.start_time }}–{{ s.end_time }}</span>
                  <span class="tw:min-w-0 tw:wrap-anywhere">{{ s.subject_name || '—' }}</span>
                  <span v-if="s.teacher_name" class="tw:min-w-0 tw:wrap-anywhere">{{ s.teacher_name }}</span>
                </span>
              </span>
            </label>
            <div class="tw:mt-3 tw:grid tw:gap-2">
              <PendingAttendanceStatus
                class="tw:grid tw:grid-cols-4 tw:gap-2"
                :student="s.student_name"
                :options="statusOptions"
                :selected="pendingMarkTouched[s.class_session_id] ? pendingMarkStatus[s.class_session_id] : undefined"
                @choose="setStatus(s.class_session_id, $event)"
              />
              <div class="tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                <Button
                  :class="control.row"
                  :disabled="pendingReportWrites.has(reportWriteKey(s.class_session_id))"
                  :variant="getSessionDiscrepancy(s.class_session_id) ? 'secondary' : 'outline'"
                  type="button"
                  @click="openReportModalForSession(s, $event)"
                >
                  <Flag aria-hidden="true" />
                  <span>{{ getSessionDiscrepancy(s.class_session_id) ? '已回報' : '回報出入' }}</span>
                </Button>
                <Button
                  :class="control.row"
                  type="button"
                  :disabled="marking(s.class_session_id)"
                  @click="submitPendingMark(s, $event.currentTarget)"
                >
                  {{ pendingMarkSubmitting[s.class_session_id] ? '送出中…' : '確認' }}
                </Button>
              </div>
            </div>
          </div>
        </div>

      </template>

      <section v-if="!pendingLoading && visibleReview.length" data-test="subject-review" class="tw:my-3 tw:grid tw:gap-2 tw:rounded-xl tw:border tw:p-4" aria-labelledby="att-review-title">
        <h3 id="att-review-title" class="tw:font-semibold">科目待核對</h3>
        <p>{{ isTeacher ? '請主任核對當天的課程，確認後再點名。' : '請核對調課後的科目與老師，確認後再點名。' }}</p>
        <ul class="tw:m-0 tw:list-none tw:divide-y tw:divide-border tw:p-0">
          <li v-for="s in visibleReview" :key="s.class_session_id" class="tw:flex tw:flex-wrap tw:gap-x-3 tw:py-2">
            <span class="tw:tabular-nums">{{ s.start_time }}–{{ s.end_time }}</span>
            <strong class="tw:wrap-anywhere">{{ s.student_name }}</strong>
            <span class="tw:wrap-anywhere">{{ s.subject_name }} · {{ s.teacher_name }}</span>
          </li>
        </ul>
      </section>

      <section v-if="!pendingLoading && visibleMarked.length" aria-labelledby="att-marked-title" class="tw:mt-4 tw:border-t tw:border-border tw:pt-4">
        <h3 id="att-marked-title" class="tw:text-tpl-body tw:font-semibold">今日已標記狀態堂次</h3>
        <p class="tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">這些堂次已有課表狀態，但沒有出現在待點名清單中，可用來和課表／評量核對。</p>
        <ul class="tw:mt-2 tw:list-none tw:divide-y tw:divide-border tw:p-0">
          <li v-for="s in visibleMarked" :key="s.class_session_id" class="tw:grid tw:min-w-0 tw:grid-cols-[minmax(0,1fr)_auto] tw:items-start tw:gap-x-3 tw:gap-y-1 tw:py-3 tw:md:grid-cols-[minmax(0,1fr)_auto_auto]">
            <span class="tw:min-w-0 tw:text-tpl-body tw:font-semibold tw:wrap-anywhere">{{ s.student_name || '—' }}</span>
            <StatusBadge class="tw:col-start-2 tw:row-start-1 tw:justify-self-end tw:md:col-start-3" :tone="markedStatusTone[s.status_label] || 'neutral'">{{ s.status_label }}</StatusBadge>
            <span class="tw:col-span-full tw:text-tpl-caption tw:tabular-nums tw:md:col-span-1 tw:md:col-start-2 tw:md:row-start-1">{{ s.start_time }}–{{ s.end_time }}</span>
            <span class="tw:col-span-full tw:flex tw:min-w-0 tw:flex-wrap tw:gap-x-3 tw:text-tpl-caption tw:text-tpl-secondary">
              <span class="tw:wrap-anywhere">{{ s.subject_name || '—' }}</span>
              <span class="tw:wrap-anywhere"><span class="tw:sr-only">老師：</span>{{ s.teacher_name || '—' }}</span>
            </span>
            <p v-if="s.status_note" class="tw:col-span-full tw:min-w-0 tw:text-tpl-caption tw:text-tpl-secondary tw:wrap-anywhere">{{ s.status_note }}</p>
          </li>
        </ul>
      </section>

      <!-- "Class missing from system" entry point (always visible per FR-004) -->
      <div class="att-missing-cta">
        <span class="material-symbols-outlined" aria-hidden="true">help</span>
        <span>有課不在列表中？</span>
        <div class="att-missing-cta-actions">
          <Button
            v-if="isTeacher"
            ref="quickAttendTrigger"
            type="button"
            :class="control.row"
            :disabled="quickSubmitting"
            :aria-expanded="quickAttendOpen"
            aria-controls="att-teacher-quick-entry"
            @click="quickAttendOpen = !quickAttendOpen"
          >
            <span class="material-symbols-outlined" aria-hidden="true">add_task</span>
            補建並點名
          </Button>
          <button class="att-missing-link" type="button" :disabled="pendingReportWrites.has(reportWriteKey(null))" @click="openReportModalMissing">點此回報</button>
        </div>
      </div>

      <!-- Teacher quick-attend inline form -->
      <div v-if="isTeacher" v-show="quickAttendOpen" id="att-teacher-quick-entry" class="tw:mt-3 tw:w-full tw:max-w-xl tw:min-w-0">
        <fieldset :disabled="quickSubmitting" aria-label="補建堂次資料" class="tw:m-0 tw:grid tw:min-w-0 tw:grid-cols-2 tw:gap-3 tw:border-0 tw:p-0">
          <div class="tw:col-span-2 tw:grid tw:min-w-0 tw:gap-1">
            <template v-if="teacherCoursesLoading">
              <p role="status" class="tw:text-tpl-caption tw:text-tpl-secondary">課程載入中…</p>
              <Skeleton aria-hidden="true" class="tw:h-11 tw:motion-reduce:animate-none" />
            </template>
            <template v-else>
              <Label for="att-quick-course" class="tw:text-tpl-body">課程 <span class="att-required">*</span></Label>
              <SearchableSelect
                class="tw:min-w-0 tw:[&_input]:text-tpl-body!"
                :disabled="quickSubmitting"
                input-id="att-quick-course"
                v-model="quickForm.studentClassId"
                :options="teacherCourseOptions"
                placeholder="搜尋課程（學生／科目）…"
              />
            </template>
            <div v-if="teacherCoursesError" class="tw:grid tw:justify-items-start tw:gap-1">
              <p role="alert" class="tw:text-tpl-body tw:text-[var(--ds-danger-text)]">{{ teacherCoursesError }}</p>
              <Button id="att-quick-retry" type="button" variant="outline" :class="control.row" @click="retryTeacherCourses">重新載入課程</Button>
            </div>
          </div>
          <div class="tw:col-span-2 tw:grid tw:min-w-0 tw:gap-1">
            <Label for="att-quick-date" class="tw:text-tpl-body">上課日期 <span class="att-required">*</span></Label>
            <Input
              id="att-quick-date"
              v-model="quickForm.date"
              :class="quickDateTimeField"
              type="date"
              :min="quickMinDate"
              :max="localTodayYmd()"
            />
            <p v-if="quickForm.date && quickForm.date < quickMinDate" role="alert" class="tw:text-tpl-body tw:text-[var(--ds-danger-text)]">超出可補登範圍（14 天），請聯絡管理員</p>
          </div>
          <div class="tw:grid tw:min-w-0 tw:gap-1">
            <Label for="att-quick-start" class="tw:text-tpl-body">開始時間 <span class="att-required">*</span></Label>
            <Input id="att-quick-start" v-model="quickForm.startTime" :class="quickDateTimeField" type="time" step="1800" />
          </div>
          <div class="tw:grid tw:min-w-0 tw:gap-1">
            <Label for="att-quick-end" class="tw:text-tpl-body">結束時間 <span class="att-required">*</span></Label>
            <Input id="att-quick-end" v-model="quickForm.endTime" :class="quickDateTimeField" type="time" step="1800" />
          </div>
          <div class="tw:col-span-2 tw:grid tw:min-w-0 tw:gap-1">
            <Label for="att-quick-status" class="tw:text-tpl-body">點名狀態 <span class="att-required">*</span></Label>
            <select id="att-quick-status" v-model="quickForm.status" class="tw:h-11 tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:py-1! tw:text-tpl-body! tw:text-foreground tw:disabled:opacity-50 tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50">
              <option v-for="opt in allStatusOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
            </select>
          </div>
        </fieldset>
        <p v-if="quickTimeError" role="alert" class="tw:mt-2 tw:text-tpl-body tw:text-[var(--ds-danger-text)] tw:wrap-anywhere">{{ quickTimeError }}</p>
        <div class="tw:mt-3 tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
          <Button type="button" variant="outline" :class="control.row" :disabled="quickSubmitting" @click="closeQuickAttend(true)">取消</Button>
          <Button type="button" :class="control.row" :disabled="quickSubmitting" @click="submitQuickAttend">
            {{ quickSubmitting ? '送出中…' : '補建並點名' }}
          </Button>
        </div>
      </div>

      <p v-if="pendingMarkMsg" role="status" class="att-msg" :class="pendingMarkMsgType">{{ pendingMarkMsg }}</p>

      <ul v-if="batchResults.length" aria-label="批次點名結果" class="tw:mt-3 tw:grid tw:list-none tw:gap-2 tw:p-0">
        <li v-for="r in batchResults" :key="r.class_session_id" class="tw:grid tw:min-w-0 tw:grid-cols-[minmax(0,1fr)_auto] tw:items-start tw:gap-x-3 tw:gap-y-1 tw:rounded-xl tw:border tw:border-border tw:px-3 tw:py-2">
          <span class="tw:font-semibold tw:[overflow-wrap:anywhere]">{{ r.student_name || `#${r.class_session_id}` }}</span>
          <StatusBadge :tone="r.success ? 'success' : 'danger'">{{ r.success ? '已到班' : '點名失敗' }}</StatusBadge>
          <span v-if="r.success ? r.data?.package_notice : r.error" class="tw:col-span-full tw:text-tpl-caption tw:text-tpl-secondary tw:[overflow-wrap:anywhere]">{{ r.success ? r.data.package_notice : r.error }}</span>
        </li>
      </ul>

      <!-- Manual Entry (collapsed) -->
      <details v-if="!isTeacher" data-guide="attendance-manual" class="tw:mt-4 tw:border-t tw:border-border">
        <summary class="tw:min-h-11 tw:cursor-pointer tw:py-3 tw:text-tpl-body tw:font-semibold tw:text-foreground">+ 手動登記</summary>
        <Tabs :model-value="dirMode" @update:model-value="switchDirMode">
          <TabsList aria-label="點名對象" class="tw:grid tw:h-auto tw:w-full tw:max-w-full tw:grid-cols-2 tw:md:w-fit">
            <TabsTrigger :disabled="dirSubmitting" value="system" class="tw:min-h-11 tw:whitespace-normal tw:text-tpl-body">已排課程學生</TabsTrigger>
            <TabsTrigger :disabled="dirSubmitting" value="external" class="tw:min-h-11 tw:whitespace-normal tw:text-tpl-body">系統外人員</TabsTrigger>
          </TabsList>
          <TabsContent value="system" class="tw:mt-3 tw:grid tw:min-w-0 tw:items-end tw:gap-3 tw:md:grid-cols-3 tw:xl:grid-cols-4">
            <div class="form-group tw:min-w-0">
              <label for="att-dir-student">學生 <span class="att-required">*</span></label>
              <SearchableSelect
                input-id="att-dir-student"
                :disabled="dirSubmitting"
                v-model="dirForm.studentId"
                :options="studentOptions"
                placeholder="搜尋學生姓名…"
                @update:modelValue="onDirStudentChange"
              />
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-dir-course">課程 <span class="att-required">*</span></label>
              <p v-if="dirCoursesLoading" role="status">載入課程中…</p>
              <div v-else-if="dirCoursesError" class="tw:grid tw:justify-items-start tw:gap-2">
                <p role="alert">無法載入這位學生的課程。</p>
                <Button type="button" variant="outline" :class="control.row" @click="onDirStudentChange(dirForm.studentId)">重新載入課程</Button>
              </div>
              <select
                v-else
                id="att-dir-course"
                v-model="dirForm.studentClassId"
                :disabled="dirSubmitting || !dirForm.studentId || dirCourses.length === 0"
              >
                <option value="">{{ !dirForm.studentId ? '請先選擇學生' : (dirCourses.length === 0 ? '此學生無進行中的課程' : '選擇課程') }}</option>
                <option v-for="c in dirCourses" :key="c.value" :value="c.value">{{ c.label }}</option>
              </select>
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-dir-date">日期 <span class="att-required">*</span></label>
              <input id="att-dir-date" :disabled="dirSubmitting" v-model="dirForm.date" type="date" />
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-dir-start">開始時間 <span class="att-required">*</span></label>
              <input id="att-dir-start" :disabled="dirSubmitting" v-model="dirForm.startTime" type="time" step="1800" />
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-dir-end">結束時間 <span class="att-required">*</span></label>
              <input id="att-dir-end" :disabled="dirSubmitting" v-model="dirForm.endTime" type="time" step="1800" />
              <p v-if="dirTimeError" class="att-field-err">{{ dirTimeError }}</p>
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-dir-status">狀態 <span class="att-required">*</span></label>
              <select id="att-dir-status" :disabled="dirSubmitting" v-model="dirForm.status">
                <option value="present">到班</option>
                <option value="late">遲到</option>
                <option value="leave">請假</option>
                <option value="absent">缺席</option>
              </select>
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-dir-memo">備註</label>
              <input id="att-dir-memo" :disabled="dirSubmitting" v-model="dirForm.memo" type="text" placeholder="選填…" />
            </div>
            <div class="tw:min-w-0">
              <Button type="button" :class="[control.row, 'tw:w-full']" :disabled="dirSubmitting" @click="submitDirQuick">
                <span v-if="dirSubmitting" class="material-symbols-outlined att-spin">progress_activity</span>
                {{ dirSubmitting ? '送出中…' : '補建並點名' }}
              </Button>
            </div>
          </TabsContent>
          <TabsContent value="external" class="tw:mt-3 tw:grid tw:min-w-0 tw:items-end tw:gap-3 tw:md:grid-cols-3 tw:xl:grid-cols-4">
            <div class="form-group tw:min-w-0">
              <label for="att-man-student">選擇學生 <span class="att-required">*</span></label>
              <SearchableSelect
                input-id="att-man-student"
                :disabled="dirSubmitting"
                v-model="manualForm.personKey"
                :options="personOptions"
                placeholder="搜尋學生姓名…"
              />
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-man-date">日期</label>
              <input :disabled="dirSubmitting" id="att-man-date" v-model="manualForm.date" type="date" />
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-man-time">時間</label>
              <input :disabled="dirSubmitting" id="att-man-time" v-model="manualForm.time" type="time" />
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-man-status">狀態</label>
              <select :disabled="dirSubmitting" id="att-man-status" v-model="manualForm.status">
                <option value="present">到班</option>
                <option value="late">遲到</option>
                <option value="leave">請假</option>
                <option value="absent">缺席</option>
              </select>
            </div>
            <div class="form-group tw:min-w-0">
              <label for="att-man-memo">備註</label>
              <input :disabled="dirSubmitting" id="att-man-memo" v-model="manualForm.memo" type="text" placeholder="選填…" />
            </div>
            <div class="tw:min-w-0">
              <Button type="button" :class="[control.row, 'tw:w-full']" @click="submitManual" :disabled="dirSubmitting">{{ dirSubmitting ? '送出中…' : '登記' }}</Button>
            </div>
          </TabsContent>
        </Tabs>

        <p v-if="manualMsg" role="status" class="att-msg" :class="manualMsgType">{{ manualMsg }}</p>
      </details>
    </SectionCard>

    <!-- Sticky batch bar (mobile) -->
    <div
      v-if="(isTeacher || branchId) && !pendingLoading && visiblePending.length && selection.count > 0"
      role="group" aria-label="已選堂次操作"
      class="att-sticky-batch att-mobile-only tw:fixed tw:inset-x-0 tw:bottom-[calc(56px+env(safe-area-inset-bottom,0px))] tw:z-50 tw:transform-gpu tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-border tw:bg-card tw:px-5 tw:py-3 tw:text-tpl-body tw:font-semibold"
    >
      <span>已選 {{ selection.count }} 堂</span>
      <Button ref="stickyBatchButton" type="button" :class="[control.row, 'tw:min-w-25']" v-bind="batchButtonAttrs" @click="submitSelectedSessions">
        {{ batchButtonLabel || '全部到班' }}
      </Button>
    </div>

    <!-- Records (today / last 7 days / selected date) -->
    <SectionCard title="出缺勤紀錄" data-guide="attendance-records">
      <template #actions>
        <span v-if="!isTeacher && recordsMode === 'week'" class="tw:text-tpl-caption tw:text-tpl-secondary">最近 7 天</span>
        <span v-else-if="recordsDate !== localTodayYmd()" class="tw:text-tpl-caption tw:text-tpl-secondary">{{ recordsDate }}</span>
      </template>
      <div class="tw:grid tw:gap-2 tw:px-4 tw:pb-4 tw:md:flex tw:md:flex-wrap tw:md:items-center tw:md:px-5">
        <!-- Admin/Director: today by default, with recent 7 days for review. -->
        <template v-if="!isTeacher">
          <div class="tw:flex tw:flex-wrap tw:gap-2" role="group" aria-label="紀錄日期範圍">
            <Button
              :class="control.row"
              :aria-pressed="isRecordToday"
              :variant="isRecordToday ? 'default' : 'outline'"
              type="button"
              @click="recordsMode = 'day'; recordsDate = localTodayYmd(); fetchRecords()"
            >今天</Button>
            <Button
              :class="control.row"
              :aria-pressed="recordsMode === 'week'"
              :variant="recordsMode === 'week' ? 'default' : 'outline'"
              type="button"
              @click="recordsMode = 'week'; recordsDate = localTodayYmd(); fetchRecords()"
            >最近 7 天</Button>
          </div>
          <input
            v-if="recordsMode === 'day'"
            v-model="recordsDate"
            type="date"
            :max="localTodayYmd()"
            class="tw:min-w-0 tw:w-full tw:md:w-auto tw:text-tpl-body"
            aria-label="查詢出缺勤日期"
            @change="fetchRecords"
            title="查詢指定日期的出缺勤紀錄"
          />
        </template>
        <input
          v-else
          v-model="recordsDate"
          type="date"
          :max="localTodayYmd()"
          class="tw:min-w-0 tw:w-full tw:md:w-auto tw:text-tpl-body"
          aria-label="查詢出缺勤日期"
          @change="fetchRecords"
          title="查詢指定日期的出缺勤紀錄"
        />
        <input v-model="searchName" type="text" placeholder="搜尋姓名…" aria-label="搜尋學生姓名" class="tw:min-w-0 tw:w-full tw:md:w-40 tw:text-tpl-body" />
        <select ref="recordStatusFilter" v-model="filterStatus" aria-label="依出缺勤狀態篩選" class="tw:min-w-0 tw:w-full tw:md:w-auto tw:text-tpl-body">
          <option value="">全部</option>
          <option value="present">到班</option>
          <option value="late">遲到</option>
          <option value="leave">請假</option>
          <option value="absent">缺席</option>
          <option value="self_study">自修</option>
        </select>
      </div>

      <p v-if="undoLeaveMessage" role="status">{{ undoLeaveMessage }}</p>
      <table :class="[dataTable.table, dataTable.stackTable, 'tw:w-full tw:border-collapse tw:wrap-anywhere']" aria-label="出缺勤紀錄">
        <thead :class="dataTable.stackHead">
          <tr>
            <th scope="col" :class="dataTable.head">學生</th>
            <th scope="col" :class="dataTable.head">日期</th>
            <th scope="col" :class="dataTable.head">時段</th>
            <th scope="col" :class="dataTable.head">科目</th>
            <th scope="col" :class="dataTable.head">老師</th>
            <th scope="col" :class="dataTable.head">分校</th>
            <th scope="col" :class="dataTable.head">狀態</th>
            <th scope="col" :class="dataTable.head">建立來源</th>
            <th scope="col" :class="dataTable.numHead">操作</th>
          </tr>
        </thead>
        <tbody :class="dataTable.stackBody">
          <tr v-for="record in filteredRecords" :key="record.id" :class="[dataTable.stackRow, 'tw:hover:bg-muted/60']">
            <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:font-semibold']">{{ record.person_name }}</td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">日期</span>
              <span class="att-record-date">{{ formatRecordDate(record.SignInDT) }}</span>
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">時段</span>
              <span class="att-time-range">{{ formatTime(record.SignInDT) }}</span>
              <span v-if="record.SignOutDT" class="att-time-sep">–{{ formatTime(record.SignOutDT) }}</span>
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">科目</span>{{ record.subject_name || '—' }}</td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">老師</span>{{ record.teacher_name || record.course_teacher_name || '—' }}</td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">分校</span>{{ record.campus_name || '—' }}</td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">狀態</span>
              <StatusBadge v-if="record.Memo === 'self_study'" tone="warning" aria-label="自修記錄">自修</StatusBadge>
              <StatusBadge v-else :tone="recordStatusTones[record.Status] || 'neutral'">{{ record.status_label }}</StatusBadge>
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">建立來源</span>
              <span :title="record.recorded_at ? `建立時間：${record.recorded_at}` : ''">
                {{ record.record_source === 'manual'
                  ? (record.recorded_by_name || '人工登記')
                  : '系統／刷卡' }}
              </span>
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:text-right']">
              <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-2">
                <!-- 自修記錄 -->
                <template v-if="record.Memo === 'self_study'">
                  <Button
                    v-if="isDirectorOrAdmin"
                    variant="outline" :class="control.row"
                    type="button"
                    @click="openConvertModal(record, $event.currentTarget)"
                  >轉換為到班</Button>
                  <Button
                    v-if="isDirectorOrAdmin"
                    variant="outline" :class="control.row"
                    type="button"
                    aria-label="刪除此記錄" title="刪除此記錄"
                    @click="openDeleteDialog(record, $event.currentTarget)"
                  ><Trash2 aria-hidden="true" /></Button>
                </template>
                <template v-else-if="['leave', 'excused', 'leave_requested'].includes(record.Status)">
                  <span v-if="record.retro_leave_without_sign_in" :data-edit-status="record.id" tabindex="-1">原點名紀錄已作廢，無法直接取消補請假</span>
                  <Button v-else-if="record.ClassSessionID && isDirectorOrAdmin" type="button" variant="outline" :class="control.row"
                    :data-edit-status="record.id" :disabled="pendingLeaveUndos.has(record.ClassSessionID)"
                    @click="undoRecordLeave(record, $event.currentTarget)">取消請假</Button>
                  <span v-else :data-edit-status="record.id" tabindex="-1">{{ !record.ClassSessionID ? '缺少堂次關聯，請聯絡主任核對紀錄' : '取消請假請洽主任' }}</span>
                  <Button v-if="!record.ClassSessionID && isDirectorOrAdmin" variant="outline" :class="control.row"
                    type="button" aria-label="刪除此記錄" title="刪除此記錄"
                    @click="openDeleteDialog(record, $event.currentTarget)"><Trash2 aria-hidden="true" /></Button>
                  <template v-if="undoErrorsBySession.has(record.ClassSessionID)">
                    <span role="alert" class="tw:tabular-nums tw:basis-full tw:text-start tw:text-[var(--ds-danger-text)]">{{ undoErrorsBySession.get(record.ClassSessionID).message }}</span>
                    <Button v-if="undoErrorsBySession.get(record.ClassSessionID).canRequestReview" type="button" variant="outline" :class="control.row"
                      @click="requestLeaveReview(record.ClassSessionID, undoErrorsBySession.get(record.ClassSessionID).message)">填寫核對需求</Button>
                  </template>
                </template>
                <!-- 一般記錄，未進入編輯 -->
                <template v-else-if="!record._editing">
                  <Button type="button" variant="outline" :class="control.row" :data-edit-status="record.id" @click="toggleRecordEditor(record, true, $event.currentTarget)">修改</Button>
                  <Button v-if="record.can_undo_own" type="button" variant="outline" :class="control.row" :disabled="undoingOwn.has(record.id)" data-testid="undo-own-mark" @click="undoOwnMark(record)">{{ undoingOwn.has(record.id) ? '復原中…' : '按錯了，復原' }}</Button>
                  <Button
                    v-if="isDirectorOrAdmin"
                    variant="outline" :class="control.row"
                    type="button"
                    aria-label="刪除此記錄" title="刪除此記錄"
                    @click="openDeleteDialog(record, $event.currentTarget)"
                  ><Trash2 aria-hidden="true" /></Button>
                </template>
                <!-- 編輯狀態 -->
                <div v-else class="tw:flex tw:max-w-full tw:flex-wrap tw:items-center tw:justify-end tw:gap-2">
                  <select v-model="record._newStatus" :disabled="record._saving" class="tw:min-h-11 tw:max-w-full tw:text-tpl-body" :aria-label="`${record.person_name || ''} 點名狀態`.trim()">
                    <option value="present">到班</option>
                    <option value="late">遲到</option>
                    <option value="leave">請假</option>
                    <option value="absent">缺席</option>
                  </select>
                  <Button type="button" :class="control.row" :disabled="record._saving" @click="saveStatusFromRow(record, $event.currentTarget)">
                    {{ record._saving ? '儲存中…' : '儲存' }}
                  </Button>
                  <Button type="button" variant="outline" :class="control.row" :disabled="record._saving" @click="toggleRecordEditor(record, false, $event.currentTarget)">取消</Button>
                  <span v-if="record._editError" role="alert" class="tw:basis-full tw:text-start tw:text-[var(--ds-danger-text)]">{{ record._editError }}</span>
                </div>
              </div>
            </td>
          </tr>
          <tr v-if="filteredRecords.length === 0">
            <td colspan="9" class="tw:p-6 tw:text-center tw:text-tpl-body tw:text-muted-foreground">
              <span v-if="recordsNotice">{{ recordsNotice }}</span>
              <span v-else-if="searchName || filterStatus">{{ recordRange }}沒有符合篩選的紀錄</span>
              <span v-else>{{ recordRange }}尚無出缺勤紀錄</span>
            </td>
          </tr>
        </tbody>
      </table>
      <template #footer>
        每 30 秒自動更新<span v-if="!recordsNotice && lastRefresh"> · 上次更新：{{ lastRefresh }}</span>
      </template>
    </SectionCard>

    <!-- Makeup Attendance (事後補點名) -->
    <SectionCard title="待補點名（已結束節次）" :count="makeupSessions.length ? makeupTotal : null" data-guide="attendance-makeup" tabindex="-1">
      <p class="tw:mx-4 tw:mb-3 tw:text-tpl-body tw:text-tpl-secondary tw:md:mx-5">
        {{ isTeacher
          ? '你過去尚未點名的已結束堂次。選擇日期範圍查詢，補登後會依課程類型更新堂次與帳務；月結請假不補尾。'
          : '過去尚未點名的已結束堂次。可選擇日期範圍查詢，補登後會依課程類型更新堂次與帳務；月結請假不補尾。' }}
      </p>
      <div class="tw:grid tw:gap-3 tw:px-4 tw:pb-4 tw:md:flex tw:md:flex-wrap tw:md:items-end tw:md:px-5">
        <label for="att-makeup-start" class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          起始日期
          <input id="att-makeup-start" v-model="makeupStartDate" type="date" class="tw:min-w-0 tw:w-full tw:text-tpl-body" />
        </label>
        <label for="att-makeup-end" class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          結束日期
          <input id="att-makeup-end" v-model="makeupEndDate" type="date" class="tw:min-w-0 tw:w-full tw:text-tpl-body" />
        </label>
        <Button type="button" :class="[control.row, 'tw:transition-colors']" :disabled="makeupLoading" @click="fetchMakeupSessions()">查詢</Button>
      </div>
      <p v-if="!isTeacher && !branchId" class="att-empty enterprise-empty">請先選擇分校</p>
      <p v-else-if="makeupLoading && !makeupLoaded" class="att-empty enterprise-empty enterprise-loading" role="status">載入中…</p>
      <p v-else-if="makeupReadError" role="alert" class="att-msg error">{{ makeupReadError }}</p>
      <p v-else-if="!makeupLoaded" class="att-empty enterprise-empty">請按「查詢」核對所選日期。</p>
      <p v-else-if="makeupSessions.length === 0 && !makeupHasMore" class="att-empty enterprise-empty">此期間沒有尚未點名的已結束節次；已點名的課不會出現在這裡</p>
      <template v-else>
        <table :class="[dataTable.table, dataTable.stackTable, 'tw:w-full tw:border-collapse tw:wrap-anywhere']" aria-label="待補點名堂次" :aria-busy="makeupLoading">
          <thead :class="dataTable.stackHead">
            <tr>
              <th scope="col" :class="dataTable.head">學生</th>
              <th scope="col" :class="dataTable.head">日期</th>
              <th scope="col" :class="dataTable.head">時段</th>
              <th scope="col" :class="dataTable.head">科目</th>
              <th scope="col" :class="dataTable.head">老師</th>
              <th scope="col" :class="dataTable.head">狀態</th>
              <th scope="col" :class="dataTable.numHead">操作</th>
            </tr>
          </thead>
          <tbody :class="dataTable.stackBody">
            <tr v-for="s in makeupSessions" :key="s.class_session_id" :class="dataTable.stackRow">
              <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:font-semibold']">{{ s.student_name || '—' }}</td>
              <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">日期</span>{{ s.session_date }}</td>
              <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">時段</span>{{ s.start_time }}–{{ s.end_time }}</td>
              <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">科目</span>{{ s.subject_name || '—' }}</td>
              <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">老師</span>{{ s.teacher_name || '—' }}</td>
              <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">狀態</span>
                <span v-if="taughtSessionStatuses.has(s.session_status)"
                  :id="`makeup-reason-${s.class_session_id}`"
                  class="tw:mb-1 tw:block tw:w-0 tw:min-w-full tw:text-tpl-caption tw:text-tpl-secondary">課程已上，缺點名紀錄</span>
                <span v-if="s.subject_review_required" class="tw:font-semibold">科目待核對</span>
                <select v-else :aria-describedby="taughtSessionStatuses.has(s.session_status) ? `makeup-reason-${s.class_session_id}` : undefined"
                  v-model="makeupMarkStatus[s.class_session_id]" :disabled="marking(s.class_session_id)" class="tw:min-h-11 tw:lg:min-w-[6.5em] tw:max-w-full tw:text-tpl-body" :aria-label="`${s.student_name || ''} 補登點名狀態`.trim()">
                  <option value="" disabled>請選擇</option>
                  <option value="present">到班</option>
                  <option value="late">遲到</option>
                  <option v-if="s.session_status === 'scheduled'" value="leave">請假</option>
                  <option value="absent">缺席</option>
                </select>
              </td>
              <td :class="[dataTable.cell, dataTable.stackCell, 'tw:text-right tw:max-lg:self-end']">
                <span v-if="s.subject_review_required">請主任核對</span>
                <Button v-else
                  type="button" :class="control.row"
                  :disabled="makeupLoading || marking(s.class_session_id) || !makeupMarkStatus[s.class_session_id]"
                  @click="submitMakeupMark(s)"
                >{{ makeupMarkSubmitting[s.class_session_id] ? '送出中…' : '補登' }}</Button>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="makeupHasMore" class="tw:flex tw:justify-center tw:p-3">
          <Button type="button" variant="outline" :class="control.row" :disabled="makeupLoading" @click="fetchMakeupSessions({ append: true })">{{ makeupLoading ? '載入中…' : '載入更多' }}</Button>
        </div>
      </template>
      <p v-if="makeupMsg" class="att-msg" :class="makeupMsgType" role="status">{{ makeupMsg }}</p>
    </SectionCard>

    <SectionCard v-if="!isTeacher && pendingSwipes.length > 0" title="未識別刷卡紀錄" data-guide="attendance-pending-swipes">
      <table :class="[dataTable.table, dataTable.stackTable, 'tw:w-full tw:border-collapse tw:wrap-anywhere']" aria-label="未識別刷卡紀錄">
        <thead :class="dataTable.stackHead">
          <tr>
            <th scope="col" :class="dataTable.head">時間</th>
            <th scope="col" :class="dataTable.head">卡片 UID</th>
            <th scope="col" :class="dataTable.head">原因</th>
            <th scope="col" :class="dataTable.numHead">操作</th>
          </tr>
        </thead>
        <tbody :class="dataTable.stackBody">
          <tr v-for="swipe in pendingSwipes" :key="swipe.id" :class="dataTable.stackRow">
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">時間</span>{{ formatTime(swipe.SwipeAt) }}</td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">卡片 UID</span><span class="tw:font-mono">{{ maskRfid(swipe.RFID) }}</span></td>
            <td :class="[dataTable.cell, dataTable.stackCell]"><span :class="dataTable.stackLabel">原因</span>{{ reasonLabel(swipe.Reason) }}</td>
            <td :class="[dataTable.cell, dataTable.stackCell, 'tw:text-right tw:max-lg:self-end']">
              <Button type="button" variant="outline" :class="control.row" @click="openSwipeDialog(swipe, $event.currentTarget)">忽略</Button>
            </td>
          </tr>
        </tbody>
      </table>
    </SectionCard>

    </component><!-- end student tab wrapper -->
  </Tabs>

  <ConfirmDialog
    v-if="!leaveConfirmOwner"
    :open="confirmDialog.visible" :title="confirmDialog.title" :description="confirmDialog.body"
    :confirm-label="confirmDialog.submitting ? '送出中…' : '確認送出'" :loading="confirmDialog.submitting"
    @update:open="onMarkConfirmOpen" @confirm="handleConfirmSubmit" @close-auto-focus="restoreMarkFocus"
  >
    <p v-if="confirmDialog.error" role="alert" class="tw:text-[var(--ds-danger-text)] tw:[overflow-wrap:anywhere]">{{ confirmDialog.error }}</p>
  </ConfirmDialog>

  <ConfirmDialog
    :open="!!dismissSwipe" title="忽略這筆刷卡紀錄？"
    :description="dismissSwipe ? formatTime(dismissSwipe.SwipeAt) + ' · ' + maskRfid(dismissSwipe.RFID) + '。忽略後，這筆紀錄會從待處理清單移除。' : ''"
    confirm-label="忽略紀錄" destructive :loading="swipeSaving"
    @update:open="onSwipeDialogOpen" @confirm="submitDismissSwipe" @close-auto-focus="restoreSwipeFocus"
  >
    <p v-if="swipeError" role="alert" class="tw:text-[var(--ds-danger-text)]">{{ swipeError }}</p>
  </ConfirmDialog>

  <!-- Schedule-discrepancy report modal -->
  <ReportDiscrepancyModal
    v-if="discrepancyModal.visible"
    :return-focus="discrepancyModal.trigger"
    :perform-report-write="performDiscrepancyWrite"
    :mode="discrepancyModal.mode"
    :branch-id="discrepancyModal.branchId || props.branchId || 0"
    :class-session-id="discrepancyModal.sessionId"
    :session-context="discrepancyModal.sessionContext"
    :existing="discrepancyModal.existing"
    @close="closeDiscrepancyModal"
    @submitted="onDiscrepancySubmitted"
    @withdrawn="onDiscrepancyWithdrawn"
  />

  <!-- Toast notifications for discrepancy actions (top-right per §5b) -->
  <Teleport to="body">
    <Transition name="sd-toast">
      <div
        v-if="discrepancyToast.visible"
        class="sd-toast"
        :class="`sd-toast-${discrepancyToast.tone}`"
        role="status"
      >
        <span class="material-symbols-outlined" aria-hidden="true">
          {{ discrepancyToast.tone === 'success' ? 'check_circle' : (discrepancyToast.tone === 'error' ? 'error' : 'info') }}
        </span>
        <span>{{ discrepancyToast.text }}</span>
      </div>
    </Transition>
    <Transition name="sd-toast">
      <div v-if="teacherToast.visible" class="sd-toast" role="status">
        <span class="material-symbols-outlined" aria-hidden="true">check_circle</span>
        <span>{{ teacherToast.text }}</span>
      </div>
    </Transition>
    <Transition name="sd-toast">
      <div
        v-if="attToast.visible"
        class="sd-toast"
        :class="`sd-toast-${attToast.tone}`"
        role="status"
        aria-live="polite"
      >
        <span class="material-symbols-outlined" aria-hidden="true">
          {{ attToast.tone === 'success' ? 'check_circle' : 'error' }}
        </span>
        <span>{{ attToast.text }}</span>
      </div>
    </Transition>
  </Teleport>

  <!-- ── Delete Attendance Dialog ── -->
  <Dialog :open="deleteDialog.visible" @update:open="open => { if (!open) closeDeleteDialog() }">
    <DialogContent
      :show-close-button="false"
      class="tw:max-h-[calc(100dvh-2rem)] tw:auto-rows-max tw:overflow-y-auto tw:wrap-anywhere"
      @close-auto-focus="restoreDeleteFocus"
    >
      <DialogHeader>
        <DialogTitle>確認刪除出缺勤紀錄</DialogTitle>
        <DialogDescription>請核對紀錄並填寫刪除原因。</DialogDescription>
      </DialogHeader>
      <dl class="tw:grid tw:min-w-0 tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-3 tw:gap-y-1 tw:text-tpl-body">
        <dt>學生</dt><dd>{{ deleteDialog.record?.person_name ?? deleteDialog.record?.student_name ?? '—' }}</dd>
        <dt>時間</dt><dd>{{ deleteDialog.record ? formatTime(deleteDialog.record.SignInDT) : '—' }}</dd>
        <dt>狀態</dt><dd>{{ deleteDialog.record?.status_label ?? deleteDialog.record?.Memo ?? '—' }}</dd>
        <dt>建立來源</dt><dd>{{ deleteDialog.record?.record_source === 'manual' ? (deleteDialog.record?.recorded_by_name || '人工登記') : '系統／刷卡' }}</dd>
      </dl>
      <div class="tw:grid tw:gap-2">
        <Label for="delete-reason">刪除原因（至少兩個字）</Label>
        <Textarea id="delete-reason" v-model="deleteDialog.reason" rows="3" required placeholder="例如：測試資料、誤刷" />
      </div>
      <DialogFooter>
        <Button type="button" variant="outline" class="tw:min-h-11" :disabled="deleteDialog.loading" @click="closeDeleteDialog">取消</Button>
        <Button type="button" variant="destructive" class="tw:min-h-11" :disabled="deleteDialog.reason.trim().length < 2 || deleteDialog.loading" @click="confirmDelete">
          {{ deleteDialog.loading ? '刪除中…' : '確認刪除' }}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>

  <!-- ── Convert Self-Study Modal ── -->
  <Dialog :open="convertModal.visible" @update:open="open => { if (!open) closeConvertModal() }">
    <DialogContent
      :show-close-button="false"
      class="tw:max-h-[calc(100dvh-2rem)] tw:auto-rows-max tw:overflow-y-auto tw:wrap-anywhere"
      @close-auto-focus="restoreConvertFocus"
    >
      <DialogHeader>
        <DialogTitle>將自修轉換為到班</DialogTitle>
        <DialogDescription>學生：{{ convertModal.record?.person_name ?? '—' }}　時間：{{ convertModal.record ? formatTime(convertModal.record.SignInDT) : '—' }}</DialogDescription>
      </DialogHeader>
      <p v-if="convertModal.coursesLoading" role="status">載入課程中…</p>
      <p v-else-if="convertModal.coursesError" role="alert">無法載入課程，請關閉後再試一次。</p>
      <p v-else-if="!convertModal.courses.length">此學生目前無進行中的課程合約，請先在「學生課程」建立課程後再操作。</p>
      <template v-else>
        <fieldset class="tw:grid tw:min-w-0 tw:gap-2" :disabled="convertModal.loading">
          <legend class="tw:mb-2 tw:font-medium">請選擇要套用的課程</legend>
          <label v-for="course in convertModal.courses" :key="course.ID" class="tw:flex tw:min-h-11 tw:min-w-0 tw:items-center tw:gap-3 tw:rounded-md tw:border tw:p-3 tw:has-checked:border-primary">
            <input v-model="convertModal.selectedId" type="radio" name="convert-course" :value="course.ID" :disabled="!(course.remaining_sessions > 0)" />
            <span class="tw:grid tw:min-w-0 tw:gap-1">
              <span class="tw:font-medium">{{ course.subject_name || '—' }}</span>
              <span>{{ course.teacher_name || '—' }}</span>
              <span>剩餘：{{ course.remaining_sessions ?? 0 }} 堂{{ course.remaining_sessions > 0 ? '' : '（堂數已滿）' }}</span>
            </span>
          </label>
        </fieldset>
        <p>轉換後將自動扣除一堂，此操作無法直接復原。</p>
      </template>
      <p v-if="convertModal.submitError" role="alert" class="tw:text-destructive">{{ convertModal.submitError }}</p>
      <DialogFooter>
        <Button type="button" variant="outline" class="tw:min-h-11" :disabled="convertModal.loading" @click="closeConvertModal">取消</Button>
        <Button v-if="convertModal.courses.length" type="button" class="tw:min-h-11" :disabled="!convertModal.selectedId || convertModal.loading" @click="confirmConvert">
          {{ convertModal.loading ? '轉換中…' : '確認轉換' }}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>

<script setup>
import { trackedFetch as fetch, quietly } from '../lib/loadingBar';
import { ymdInTaipei, recentDaysRangeTaipei } from '@/lib/sessionDates.js';
import { withPoolNotice } from '../lib/sharedPoolNotice.js';
import { ref, computed, reactive, nextTick, onMounted, onBeforeUnmount, watch } from 'vue';
import { supabase } from '../supabase';
import SearchableSelect from '../components/SearchableSelect.vue';
import ReportDiscrepancyModal from '../components/ReportDiscrepancyModal.vue';
import TeacherAdjustModal from '../components/TeacherAdjustModal.vue';
import TeacherMonthlyAttendance from '../components/TeacherMonthlyAttendance.vue';
import TeacherCorrectionRequests from '../components/TeacherCorrectionRequests.vue';
import { ArrowRight, CircleCheck, Flag, RefreshCw, Search, Trash2 } from 'lucide-vue-next';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../components/ui/dialog';
import { Label } from '../components/ui/label';
import { Input } from '../components/ui/input';
import { Skeleton } from '../components/ui/skeleton';
import { Textarea } from '../components/ui/textarea';
import PendingAttendanceStatus from '../components/PendingAttendanceStatus.vue';
import { Button } from '../components/ui/button';
import { ConfirmDialog } from '../components/app-overlay';
import { PageHeader, SectionCard, SelectionBar, StatusBadge, StatStrip, StatItem } from '../components/ui/page';
import AttendanceDisclosureSummary from '../components/AttendanceDisclosureSummary.vue';
import { control, dataTable, pageShell, surface } from '../components/ui/page/tones.js';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '../components/ui/tabs';
import { useTimeoutFn } from '@vueuse/core';
import { findAttendanceLessons } from '../lib/findAttendanceLessons';
import { useSelection } from '../composables/useSelection';
import { fetchMyDiscrepancies, STATUS_LABELS as DISCREPANCY_STATUS_LABELS } from '../lib/scheduleDiscrepanciesApi';
import { classifyAttendanceSessionRows, matchesAttendanceReceipt } from '../lib/sessionConsistency';
import { makeupPageSize, nextMakeupPage, readMakeupPage, recordPageComplete, reviewPageMatches } from '../lib/attendancePages';
import { attendanceMarkConfirmHint } from '../lib/attendanceMarkConfirmHint';
import { httpFailureMessage } from '../lib/humanizeApiErrorMessage';
import { undoLeaveWithPreview, requestLeaveReview } from '../lib/leaveUndo';
import { trackAdoptionEvent } from '../lib/adoptionTelemetry';
import { previewSuccessorLeave, applySuccessorLeave, successorImpactItems, leaveWithRenewalShift } from '../lib/leaveSuccessorShift.js';
import SuccessorLeaveBlockers from '../components/course-management/SuccessorLeaveBlockers.vue';
import ConfirmDialogHost from '../components/course-management/ConfirmDialogHost.vue';
import { askConfirm, confirmState, settleConfirm } from '../composables/useConfirmDialog';

const disclosureCard = [surface.card, 'att-secondary-summary tw:group tw:mt-3 tw:min-w-0'];

const props = defineProps({
  branchId: [String, Number],
  userRole: String,
  userId: [String, Number],
  appShell: Boolean,
});
const emit = defineEmits(['navigate', 'navigate-learning', 'navigate-context']);
const leaveBlockers = ref([]);
const leaveBlockerDate = ref('');
const leaveConfirmOwner = ref(null);
const statusEditOwner = ref(0);
function confirmSuccessorLeave(message) {
  return confirmOwnedLeave({ title: '請假與續約順延影響', message, confirmLabel: '確認請假與順延' });
}
async function confirmOwnedLeave(options) {
  const answer = askConfirm(options);
  const owner = confirmState.value;
  leaveConfirmOwner.value = owner;
  try { return await answer; } finally { if (leaveConfirmOwner.value === owner) leaveConfirmOwner.value = null; }
}
// An unmarked lesson (pending or make-up list) is where a director's leave can shift a pre-created renewal (#4578).
// Resolves 'ordinary' to continue with the ordinary leave; any other value means this call already handled the lesson.
async function leaveUnmarkedWithShift(sessionId, token, fail, stillVisible = () => true) {
  leaveBlockers.value = [];
  const owner = statusEditOwner.value;
  try {
    return await leaveWithRenewalShift({
      role: props.userRole, sessionId, token, ask: confirmSuccessorLeave, owns: () => statusEditOwner.value === owner && stillVisible(),
      onBlocked: (plan) => { leaveBlockers.value = plan.blockers; leaveBlockerDate.value = plan.leave_session.date || ''; fail('續約順延有阻擋原因，這堂沒有請假；請看頁面上方的說明'); },
    });
  } catch (e) {
    fail('請假失敗：' + (e.message || '網路錯誤'));
    throw e;
  }
}
function cancelLeaveConfirmation() { if (leaveConfirmOwner.value && confirmState.value === leaveConfirmOwner.value) settleConfirm(false); }
onBeforeUnmount(() => { statusEditOwner.value += 1; cancelLeaveConfirmation(); });
watch(() => [props.branchId, props.userRole, props.userId], () => { statusEditOwner.value += 1; cancelLeaveConfirmation(); leaveBlockers.value = []; leaveBlockerDate.value = ''; }, { flush: 'sync' });

const isTeacher = computed(() => props.userRole === 'teacher');
const isDirectorOrAdmin = computed(() => props.userRole === 'director' || props.userRole === 'super_admin');

function goToLearningRecords() {
  if (isTeacher.value) {
    emit('navigate-learning', { branchId: props.branchId, listOnly: true });
  } else {
    emit('navigate', 'learning');
  }
}

// ── Tab state ──
const activeTab = ref('student');

function switchTab(tab) {
  if (activeTab.value === tab) return;
  activeTab.value = tab;
  if (tab === 'teacher') fetchTeacherRecords();
}

// ── Teacher Attendance state ──
const teacherRecords  = ref([]);
const teacherUnclosed = ref([]);
const teacherLoading  = ref(false);
const teacherRecordsError = ref(false);
const teacherUnclosedError = ref(false);
let teacherRequest = 0;
const teacherDate     = ref(ymdInTaipei());
const teacherDayLabel = computed(() => teacherDate.value === ymdInTaipei() ? '今日' : teacherDate.value);

// 當天每位老師一列（後端依課表重算，跟月出勤表同一套規則）；有課沒刷的老師也在裡面
const teacherDays = ref([]);
const punchHistory = ref(null);
const teacherHistoryTable = ref(null);
const teacherRecordTotal = ref(0);
const teacherNextPage = ref(null);
let teacherLoadedPage = 0;
const teacherMoreLoading = ref(false);
const teacherMoreError = ref(false);
const teacherHistoryChanged = ref(false);
const teacherRecordsComplete = ref(false);
function showPunchHistory() {
  punchHistory.value.open = true;
  const summary = punchHistory.value.querySelector('summary');
  summary.focus();
  summary.scrollIntoView({ block: 'start' });
}
const teacherDayRows = computed(() => teacherDays.value.map(day => {
  const matches = teacherRecords.value.filter(record =>
    record.teacher_id === day.teacher_id && record.sign_in_dt?.slice(11, 16) === day.sign_in);
  return { ...day, record: teacherRecordsComplete.value && !day.corrected && matches.length === 1 ? matches[0] : null };
}));

// 真正需要人工介入的異常：有課遲到 / 有課沒刷
const teacherAnomalies = computed(() =>
  teacherDayRows.value.filter(r => r.status === 'late' || r.status === 'missed')
);

// 行政出勤：有刷卡但當天無排課，屬正常到班，不需人工處理
const teacherOnDuty = computed(() =>
  teacherDayRows.value.filter(r => r.status === 'admin')
);

const teacherStats = computed(() => ({
  total:  teacherDays.value.filter(day => day.sign_in != null || day.anomaly).length,
  late:   teacherDayRows.value.filter(r => r.status === 'late').length,
  missed: teacherDayRows.value.filter(r => r.status === 'missed').length,
}));

const adjustModal = reactive({ visible: false, record: null });
const teacherAdjustBlocked = computed(() => teacherLoading.value || teacherMoreLoading.value || teacherHistoryChanged.value);

const TEACHER_STATUS_LABEL = {
  normal:         '準時到班',
  late:           '遲到',
  early_leave:    '早退',
  missed:         '有課未刷卡',
  adjusted:       '已補卡',
  pending_review: '系統待確認',
  source_only:    '行政出勤',
  no_record:      '未打卡',
};
const teacherRecordTones = { normal: 'success', source_only: 'success', late: 'danger', early_leave: 'warning', missed: 'danger' };

function teacherStatusLabel(s) { return TEACHER_STATUS_LABEL[s] ?? s; }

let adjustTrigger = null;
function openAdjust(record, trigger) {
  if (teacherAdjustBlocked.value) return;
  adjustTrigger = trigger;
  adjustModal.record  = record;
  adjustModal.visible = true;
}

async function onAdjustSubmitted() {
  const trigger = adjustTrigger;
  const closingDialog = document.activeElement?.closest('[role="dialog"]');
  const campus = props.branchId;
  const date = teacherDate.value;
  adjustModal.visible = false;
  showTeacherToast('補卡成功');
  const refresh = fetchTeacherRecords({ throughPage: teacherLoadedPage });
  const request = teacherRequest;
  await refresh;
  await nextTick();
  const history = punchHistory.value;
  if (!history || request !== teacherRequest || props.branchId !== campus || teacherDate.value !== date || adjustModal.visible) return;
  const active = document.activeElement;
  if (active !== document.body && active !== trigger && !closingDialog?.contains(active)) return;
  const key = trigger?.dataset.punchAdjust;
  const replacement = key && history.closest('[role="tabpanel"]')?.querySelector(`[data-punch-adjust="${CSS.escape(key)}"]`);
  (replacement && !replacement.disabled ? replacement : history.querySelector('summary'))?.focus();
}

const teacherMonth = ref(null);
function onCorrectionDecided(text) {
  showTeacherToast(text);
  fetchTeacherRecords({ throughPage: teacherLoadedPage });
  teacherMonth.value?.load?.();
}

const teacherToast = reactive({ visible: false, text: '' });
let teacherToastTimer = null;
function showTeacherToast(text) {
  clearTimeout(teacherToastTimer);
  teacherToast.text    = text;
  teacherToast.visible = true;
  teacherToastTimer = setTimeout(() => { teacherToast.visible = false; }, 3000);
}

// ── 月報匯出 refs ──
const exportMonthRef    = ref(ymdInTaipei().slice(0, 7));
const exportMonthLoading = ref(false);

async function exportTeacherMonthly() {
  if (exportMonthLoading.value) return;
  exportMonthLoading.value = true;
  try {
    const token = await getToken();
    if (!token) return;
    const url = `/api/v1/teacher-attendance/export-monthly?year_month=${exportMonthRef.value}&campus_id=${props.branchId}`;
    const res = await fetch(url, { headers: { Authorization: `Bearer ${token}` } });
    if (!res.ok) {
      showAttToast('匯出失敗，請稍後再試', 'error');
      return;
    }
    const blob = await res.blob();
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `teacher-attendance-${exportMonthRef.value}.xlsx`;
    a.click();
    URL.revokeObjectURL(a.href);
  } catch {
    showAttToast('匯出失敗，請稍後再試', 'error');
  } finally {
    exportMonthLoading.value = false;
  }
}

// ── 出缺勤記錄通用 toast ──
const attToast = reactive({ visible: false, text: '', tone: 'success' });
let attToastTimer = null;
function showAttToast(text, tone = 'success') {
  clearTimeout(attToastTimer);
  attToast.text    = text;
  attToast.tone    = tone;
  attToast.visible = true;
  attToastTimer = setTimeout(() => { attToast.visible = false; }, tone === 'error' ? 3000 : 2000);
}

// ── 刪除記錄 Dialog ──
const deleteDialog = reactive({ visible: false, record: null, reason: '', loading: false });

const recordStatusFilter = ref(null);
const undoLeaveMessage = ref('');
const pendingLeaveUndos = ref(new Set());
const undoErrorsBySession = ref(new Map());
let deleteTrigger;
function restoreDeleteFocus(event) {
  event.preventDefault();
  const target = deleteTrigger?.isConnected ? deleteTrigger : recordStatusFilter.value;
  target?.focus();
}
function openDeleteDialog(record, trigger) {
  deleteTrigger = trigger;
  deleteDialog.record  = record;
  deleteDialog.reason  = '';
  deleteDialog.loading = false;
  deleteDialog.visible = true;
}
function closeDeleteDialog() {
  if (deleteDialog.loading) return;
  deleteDialog.visible = false;
}
async function confirmDelete() {
  if (deleteDialog.reason.trim().length < 2 || deleteDialog.loading) return;
  deleteDialog.loading = true;
  try {
    const token = await getToken();
    const res = await fetch(`/api/v1/attendance/${deleteDialog.record.id}`, {
      method: 'DELETE',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
      body: JSON.stringify({ void_reason: deleteDialog.reason.trim() }),
    });
    const json = await res.json().catch(() => ({}));
    if (res.ok) {
      deleteTrigger = null;
      deleteDialog.visible = false;
      showAttToast('已刪除記錄', 'success');
      await fetchRecords();
    } else {
      showAttToast('刪除失敗：' + httpFailureMessage(res.status, json), 'error');
    }
  } catch {
    showAttToast('刪除失敗：網路錯誤', 'error');
  } finally {
    deleteDialog.loading = false;
  }
}

// Teacher takes back a mark they just made (the server decides who may: record.can_undo_own).
const undoingOwn = ref(new Set());
async function undoOwnMark(record) {
  if (undoingOwn.value.has(record.id) || !confirm(`復原 ${record.person_name || ''} 的這筆點名？這堂會回到「還沒點名」。`)) return;
  undoingOwn.value = new Set(undoingOwn.value).add(record.id);
  try {
    const token = await getToken();
    const res = await fetch(`/api/v1/attendance/${record.id}`, {
      method: 'DELETE',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
      body: JSON.stringify({}),
    });
    const json = await res.json().catch(() => ({}));
    if (res.ok) showAttToast('已復原，這堂回到還沒點名', 'success');
    else showAttToast('復原失敗：' + httpFailureMessage(res.status, json), 'error');
    await Promise.all([fetchPendingSessions(), fetchRecords()]);
  } catch {
    showAttToast('復原失敗：網路錯誤', 'error');
  } finally {
    const next = new Set(undoingOwn.value); next.delete(record.id); undoingOwn.value = next;
  }
}

// ── 自修轉到班 Modal ──
const convertModal = reactive({
  visible: false, record: null,
  courses: [], coursesLoading: false, coursesError: false,
  selectedId: null, loading: false, submitError: '',
});

let convertTrigger;
let convertRequest = 0;
function restoreConvertFocus(event) {
  event.preventDefault();
  const target = convertTrigger?.isConnected ? convertTrigger : recordStatusFilter.value;
  target?.focus();
}
async function openConvertModal(record, trigger) {
  const request = ++convertRequest;
  convertTrigger = trigger;
  convertModal.coursesError = false;
  convertModal.submitError = '';
  convertModal.record       = record;
  convertModal.selectedId   = null;
  convertModal.loading      = false;
  convertModal.courses      = [];
  convertModal.coursesLoading = true;
  convertModal.visible      = true;
  try {
    const token = await getToken();
    const studentId = record.StudentID;
    const res = await fetch(`/api/v1/student-classes?student_id=${studentId}`, {
      headers: { Authorization: `Bearer ${token}` },
    });
    if (!res.ok) throw new Error('course lookup failed');
    const json = await res.json();
    const list = json.data ?? json ?? [];
    if (request === convertRequest) convertModal.courses = list.filter(c => (c.remaining_sessions ?? 0) >= 0);
  } catch {
    if (request === convertRequest) convertModal.coursesError = true;
  } finally {
    if (request === convertRequest) convertModal.coursesLoading = false;
  }
}
function closeConvertModal() {
  if (convertModal.loading) return;
  convertRequest++;
  convertModal.visible = false;
}
async function confirmConvert() {
  if (!convertModal.selectedId || convertModal.loading) return;
  convertModal.loading = true;
  convertModal.submitError = '';
  try {
    const token = await getToken();
    const res = await fetch(`/api/v1/attendance/${convertModal.record.id}/convert-to-attended`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
      body: JSON.stringify({ student_class_id: convertModal.selectedId }),
    });
    const json = await res.json().catch(() => ({}));
    if (res.ok) {
      convertTrigger = null;
      convertModal.visible = false;
      showAttToast(`已轉換為到班，已扣除一堂（剩餘 ${json.remaining_sessions} 堂）`, 'success');
      await fetchRecords();
    } else {
      convertModal.submitError = '轉換失敗：' + httpFailureMessage(res.status, json);
    }
  } catch {
    convertModal.submitError = '轉換失敗：網路錯誤';
  } finally {
    convertModal.loading = false;
  }
}

async function readTeacherAttendance(path, token) {
  const response = await fetch(path, { headers: { Authorization: `Bearer ${token}` } });
  if (!response.ok) throw new Error('Teacher attendance unavailable');
  return response.json();
}

function teacherRecordsPath(date, campus, page) {
  return `/api/v1/teacher-attendance?date=${encodeURIComponent(date)}&campus_id=${encodeURIComponent(campus)}&page=${page}`;
}

function applyTeacherRecordsPage(result, page) {
  if (!Array.isArray(result.data) || (result.current_page != null && Number(result.current_page) !== page)) {
    throw new Error('Unexpected teacher attendance page');
  }
  const records = new Map(teacherRecords.value.map(row => [row.id, row]));
  if (page > 1 && (result.total !== teacherRecordTotal.value || result.last_page < page ||
    result.data.some(row => records.has(row.id)))) {
    teacherHistoryChanged.value = true;
    teacherNextPage.value = null;
    return;
  }
  for (const row of result.data) records.set(row.id, row);
  teacherLoadedPage = page;
  teacherRecords.value = [...records.values()];
  teacherRecordTotal.value = result.total ?? records.size;
  teacherNextPage.value = page < (result.last_page ?? 1) ? page + 1 : null;
  teacherHistoryChanged.value = !teacherNextPage.value && records.size !== teacherRecordTotal.value;
  // Only pair an anomaly with a record when both came from the same complete response.
  teacherRecordsComplete.value = page === 1 && !teacherNextPage.value && !teacherHistoryChanged.value;
}

async function loadMoreTeacherRecords(event) {
  const button = event?.currentTarget;
  if (button && teacherLoading.value) return;
  const page = teacherNextPage.value;
  if (!page || teacherMoreLoading.value || adjustModal.visible) return;
  const request = teacherRequest;
  const campus = props.branchId;
  const date = teacherDate.value;
  const isCurrent = () => request === teacherRequest && campus === props.branchId && date === teacherDate.value;
  const previousCount = teacherRecords.value.length;
  teacherMoreLoading.value = true;
  teacherMoreError.value = false;
  try {
    const token = await getToken();
    if (!isCurrent()) return;
    const result = await readTeacherAttendance(teacherRecordsPath(date, campus, page), token);
    if (!isCurrent()) return;
    const restoreFocus = document.activeElement === button;
    applyTeacherRecordsPage(result, page);
    await nextTick();
    if (isCurrent() && restoreFocus) teacherHistoryTable.value?.tBodies[0]?.rows[previousCount]?.focus();
  } catch {
    if (isCurrent()) teacherMoreError.value = true;
  } finally {
    if (isCurrent()) teacherMoreLoading.value = false;
  }
}

async function fetchTeacherRecords({ throughPage = 1 } = {}) {
  adjustModal.visible = false;
  adjustModal.record = null;
  const request = ++teacherRequest;
  const campus = props.branchId;
  const date = teacherDate.value;
  teacherRecords.value = [];
  teacherLoadedPage = 0;
  teacherNextPage.value = null;
  teacherHistoryChanged.value = false;
  teacherRecordsComplete.value = false;
  teacherRecordTotal.value = 0;
  teacherMoreError.value = false;
  teacherMoreLoading.value = false;
  teacherDays.value = [];
  teacherUnclosed.value = [];
  teacherRecordsError.value = false;
  teacherUnclosedError.value = false;
  teacherLoading.value = Boolean(campus);
  if (!campus) return;
  try {
    const token = await getToken();
    const [records, unclosed] = await Promise.allSettled([
      readTeacherAttendance(teacherRecordsPath(date, campus, 1), token),
      readTeacherAttendance(`/api/v1/teacher-attendance/unclosed?date=${date}&campus_id=${campus}`, token),
    ]);
    if (request !== teacherRequest || campus !== props.branchId || date !== teacherDate.value) return;
    if (records.status === 'fulfilled') {
      applyTeacherRecordsPage(records.value, 1);
      teacherDays.value = records.value.days ?? [];
    } else teacherRecordsError.value = true;
    if (unclosed.status === 'fulfilled') teacherUnclosed.value = unclosed.value.data ?? [];
    else teacherUnclosedError.value = true;
    // Rebuild only the pages the user had open before confirming a correction.
    for (let page = 2; page <= throughPage && teacherNextPage.value === page; page++) {
      await loadMoreTeacherRecords();
      if (request !== teacherRequest || campus !== props.branchId || date !== teacherDate.value) return;
    }
  } catch {
    if (request === teacherRequest) {
      teacherRecordsError.value = true;
      teacherUnclosedError.value = true;
    }
  } finally {
    if (request === teacherRequest) teacherLoading.value = false;
  }
}

async function exportTeacherCsv() {
  if (!props.branchId) return;
  const { data: { session } } = await supabase.auth.getSession();
  const token = session?.access_token;
  const url = `/api/v1/teacher-attendance/export?date_from=${teacherDate.value}&date_to=${teacherDate.value}&format=csv&campus_id=${props.branchId}`;
  const res = await fetch(url, { headers: { Authorization: `Bearer ${token}` } });
  if (!res.ok) return;
  const blob = await res.blob();
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `teacher-attendance-${teacherDate.value}.csv`;
  a.click();
  URL.revokeObjectURL(a.href);
}

const statusOptions = [
  { value: 'present', label: '到班', short: '到' },
  { value: 'late', label: '遲到', short: '遲' },
  { value: 'leave', label: '請假', short: '假' },
];

// issue 765 完整出缺席狀態（鏡像後端 AttendanceStatus registry）。快捷按鈕只列常用狀態，缺席保留在「更多點名狀態」；
// 補登/詳細選單提供全部，含試聽 / 輔導 / 值班 / 補課 / 停課。
const allStatusOptions = [
  ...statusOptions,
  { value: 'absent', label: '缺席', short: '缺' },
  { value: 'trial', label: '試聽有到' },
  { value: 'trial_absent', label: '試聽未到' },
  { value: 'tutoring', label: '輔導有到' },
  { value: 'tutoring_absent', label: '輔導未到' },
  { value: 'duty', label: '值班' },
  { value: 'makeup', label: '補課' },
  { value: 'suspended', label: '停課' },
];
const statusLabelMap = {
  present: '到班', late: '遲到', leave: '請假', excused: '請假', absent: '缺席',
  trial: '試聽有到', trial_absent: '試聽未到', tutoring: '輔導有到', tutoring_absent: '輔導未到',
  duty: '值班', makeup: '補課', suspended: '停課',
};

const records = ref([]);
const pendingSwipes = ref([]);
const studentList = ref([]);
const searchName = ref('');
const filterStatus = ref('');
const lastRefresh = ref('');
const manualMsg = ref('');
const manualMsgType = ref('');

const pendingSessions = ref([]);
const reviewSessions = ref([]);
const sessionStatusRows = ref([]);
// 已標記狀態的色調：只有缺席用紅色，到班不該看起來像錯誤。
const markedStatusTone = { 到班: 'success', 遲到: 'warning', '請假(待審)': 'warning', 缺席: 'danger' };
const pendingLoading = ref(true);
const pendingLoadError = ref('');
let pendingRequest = 0;
const pendingMarkStatus = ref({});
const pendingMarkSubmitting = ref({});
const pendingMarkMsg = ref('');
const pendingMarkMsgType = ref('');
const todaySessionTotal = ref(0);
const fetchError = ref('');

// Batch selection
const findToday = ref(false);
const findTodayButton = ref(null);
const findTodayField = ref(null);
const todayQuery = ref('');
const searchingToday = computed(() => !!todayQuery.value.trim());
const visiblePending = computed(() => findAttendanceLessons(pendingSessions.value, todayQuery.value));
const visibleReview = computed(() => findAttendanceLessons(reviewSessions.value, todayQuery.value));
const visibleMarked = computed(() => findAttendanceLessons(sessionStatusRows.value, todayQuery.value));
const matchesToday = computed(() => visiblePending.value.length + visibleReview.value.length + visibleMarked.value.length);

async function toggleTodaySearch() {
  findToday.value = !findToday.value;
  todayQuery.value = '';
  await nextTick();
  (findToday.value ? findTodayField : findTodayButton).value?.$el?.focus();
}

// Batch actions must never submit a hidden student. Dropped selections are not restored on clear.
function canMarkPresent(row) {
  return (pendingMarkStatus.value[row.class_session_id] ?? 'present') === 'present';
}
const selection = useSelection(visiblePending, { key: 'class_session_id', canSelect: canMarkPresent });
const batchResults = ref([]);
let attendanceScope = 0;

const confirmDialog = reactive({ visible: false, title: '', body: '', onConfirm: () => {}, submitting: false, error: '' });

let markTrigger = null;
let markSection = null;
function restoreMarkFocus(event) {
  const target = markTrigger?.isConnected ? markTrigger : markSection;
  if (!target?.getClientRects().length || leaveConfirmOwner.value) return;
  event.preventDefault();
  target.focus();
}

// The shared action requests dismissal on click. Keep the dialog available for errors until the write succeeds.
function onMarkConfirmOpen(open) {
  if (!open) queueMicrotask(() => {
    if (!confirmDialog.submitting) confirmDialog.visible = false;
  });
}

async function handleConfirmSubmit() {
  if (confirmDialog.submitting) return;
  confirmDialog.submitting = true;
  confirmDialog.error = '';
  try {
    await confirmDialog.onConfirm();
    confirmDialog.visible = false;
  } catch (e) {
    confirmDialog.error = e?.message || '送出失敗，請稍後再試';
  } finally {
    confirmDialog.submitting = false;
  }
}

const taughtSessionStatuses = new Set(['attended', 'completed']);
const makeupSessions = ref([]);
const makeupLoading = ref(false);
const makeupMarkStatus = ref({});
const makeupMarkSubmitting = pendingMarkSubmitting;
const makeupMsg = ref('');
const makeupMsgType = ref('');
let makeupStride = makeupPageSize;
const makeupHasMore = ref(false);
const makeupTotal = ref(0);
const makeupRange = recentDaysRangeTaipei(8);
const makeupStartDate = ref(makeupRange.start);
const makeupEndDate = ref(makeupRange.end);
const makeupLoaded = ref(false);
const makeupReadError = ref('');
const makeupHint = computed(() => {
  if (makeupLoading.value && !makeupLoaded.value) return '正在核對待補點名…';
  if (!makeupLoaded.value || makeupReadError.value) return '待補點名還沒核對';
  const today = localTodayYmd();
  if (makeupStartDate.value > today || makeupEndDate.value < today) return '待補點名的查詢日期未含今天';
  if (makeupSessions.value.some(row => row.session_date === today)) return '今天還有待補點名的課';
  return makeupHasMore.value ? '待補點名清單尚未載完' : '';
});

function focusMakeupList() {
  const panel = document.querySelector('[data-guide="attendance-makeup"]');
  panel?.focus({ preventScroll: true });
  panel?.scrollIntoView?.({ block: 'start' });
}

let refreshTimer = null;

const manualForm = ref({
  personKey: '',
  date: ymdInTaipei(),
  time: new Date().toTimeString().slice(0, 5),
  status: 'present',
  memo: ''
});

// ── Director: system-student quick-attend ──────────────────────────────
const dirMode = ref('system'); // 'system' | 'external'
const dirCourses = ref([]);
const dirCoursesLoading = ref(false);
const dirCoursesError = ref(false);
let courseLookup = 0;
const dirSubmitting = ref(false);
const dirTimeError = ref('');
const dirForm = ref({
  studentId: '',
  studentClassId: '',
  date: ymdInTaipei(),
  startTime: (() => { const d = new Date(); return `${String(d.getHours()).padStart(2,'0')}:${d.getMinutes() < 30 ? '00' : '30'}`; })(),
  endTime: (() => { const d = new Date(); const h = d.getMinutes() < 30 ? d.getHours() : (d.getHours() + 1) % 24; return `${String(h).padStart(2,'0')}:${d.getMinutes() < 30 ? '30' : '00'}`; })(),
  status: 'present',
  memo: '',
});

const studentOptions = computed(() =>
  studentList.value.map(s => ({ value: String(s.id), label: `${s.name}（學生）` }))
);

function switchDirMode(mode) {
  dirMode.value = mode;
  manualMsg.value = '';
  dirTimeError.value = '';
}

async function onDirStudentChange(studentId) {
  const lookup = ++courseLookup;
  dirForm.value.studentClassId = '';
  dirCourses.value = [];
  dirTimeError.value = '';
  dirCoursesError.value = false;
  dirCoursesLoading.value = Boolean(studentId);
  if (!studentId) return;
  try {
    const token = await getToken();
    if (lookup !== courseLookup) return;
    const query = new URLSearchParams({ student_id: studentId, per_page: '100', status: 'active' });
    const res = await fetch(`/api/v1/student-classes?${query}`, {
      headers: { Authorization: `Bearer ${token}` },
    });
    if (!res.ok) throw new Error('Course lookup failed');
    const data = await res.json();
    if (lookup !== courseLookup) return;
    const list = data.data ?? data;
    dirCourses.value = list.map(c => ({
      value: String(c.ID || c.id),
      label: `${c.student_name || ''}・${c.subject_name || c.subject || ''}（${c.teacher_name || ''}）`,
    }));
  } catch {
    if (lookup === courseLookup) dirCoursesError.value = true;
  } finally {
    if (lookup === courseLookup) dirCoursesLoading.value = false;
  }
}

async function submitDirQuick() {
  if (dirSubmitting.value) return;
  const lookup = courseLookup;
  dirTimeError.value = '';
  manualMsg.value = '';
  if (!dirForm.value.studentId || !dirCourses.value.some(c => c.value === dirForm.value.studentClassId)) {
    manualMsg.value = '請選擇學生與課程';
    manualMsgType.value = 'error';
    return;
  }
  if (dirForm.value.startTime >= dirForm.value.endTime) {
    dirTimeError.value = '結束時間須晚於開始時間';
    return;
  }
  dirSubmitting.value = true;
  try {
    const token = await getToken();
    if (lookup !== courseLookup) return;
    const res = await fetch('/api/v1/attendance', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({
        StudentClassID: Number(dirForm.value.studentClassId),
        SessionDate: dirForm.value.date,
        StartTime: dirForm.value.startTime + ':00',
        EndTime: dirForm.value.endTime + ':00',
        Status: dirForm.value.status,
        Memo: dirForm.value.memo || '',
        mark_mode: 'arrival',
      }),
    });
    const result = await res.json().catch(() => ({}));
    if (lookup !== courseLookup) return;
    if (res.ok) {
      manualMsg.value = withPoolNotice('已補建堂次並完成點名', result);
      manualMsgType.value = 'success';
      dirForm.value.studentId = '';
      dirForm.value.studentClassId = '';
      dirForm.value.memo = '';
      dirCourses.value = [];
      fetchRecords();
    } else {
      manualMsg.value = '補建失敗：' + httpFailureMessage(res.status, result);
      manualMsgType.value = 'error';
    }
  } catch {
    if (lookup !== courseLookup) return;
    manualMsg.value = '補建失敗：網路錯誤';
    manualMsgType.value = 'error';
  } finally {
    dirSubmitting.value = false;
  }
}

// ── Teacher: quick-attend inline form ─────────────────────────────────
const quickDateTimeField = 'tw:h-11 tw:py-1! tw:text-[length:var(--tpl-text-body)]! tw:md:text-[length:var(--tpl-text-body)]! tw:tabular-nums';
const quickAttendOpen = ref(false);
const quickAttendTrigger = ref(null);
function closeQuickAttend(fromCancel = false) {
  const active = document.activeElement;
  const returnFocus = fromCancel || active === document.body || active?.closest('#att-teacher-quick-entry');
  quickAttendOpen.value = false;
  if (returnFocus) nextTick(() => quickAttendTrigger.value?.$el?.focus());
}
const quickSubmitting = ref(false);
const quickTimeError = ref('');
const teacherCourses = ref([]);
const teacherCoursesLoading = ref(false);
const teacherCoursesError = ref('');

const roundToHalfHour = () => {
  const d = new Date();
  const mins = d.getMinutes();
  const rounded = mins < 30 ? 0 : 30;
  return `${String(d.getHours()).padStart(2,'0')}:${String(rounded).padStart(2,'0')}`;
};
const halfHourLater = () => {
  const d = new Date();
  const mins = d.getMinutes();
  if (mins < 30) { return `${String(d.getHours()).padStart(2,'0')}:30`; }
  const next = (d.getHours() + 1) % 24;
  return `${String(next).padStart(2,'0')}:00`;
};

const localTodayYmd = () => ymdInTaipei();

const quickMinDate = (() => {
  return ymdInTaipei(new Date(Date.now() - 14 * 86400000));
})();

const quickForm = ref({
  studentClassId: '',
  date: localTodayYmd(),
  startTime: roundToHalfHour(),
  endTime: halfHourLater(),
  status: 'present',
});

const teacherCourseOptions = computed(() =>
  teacherCourses.value.map(c => ({
    value: String(c.ID || c.id),
    label: `${c.student_name || ''}・${c.subject_name || c.subject || ''}`,
  }))
);

async function fetchTeacherCourses() {
  if (!isTeacher.value) return;
  teacherCoursesLoading.value = true;
  teacherCoursesError.value = '';
  try {
    const token = await getToken();
    const res = await fetch('/api/v1/student-classes?per_page=200&status=active', {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (res.ok) {
      const data = await res.json();
      teacherCourses.value = data.data || data || [];
    } else {
      teacherCoursesError.value = '課程載入失敗，請重試';
    }
  } catch (e) {
    teacherCoursesError.value = '課程載入失敗：網路錯誤';
  } finally {
    teacherCoursesLoading.value = false;
  }
}

async function retryTeacherCourses(event) {
  const retryHadFocus = document.activeElement === event.currentTarget;
  await fetchTeacherCourses();
  await nextTick();
  if (retryHadFocus && quickAttendOpen.value && document.activeElement === document.body) {
    document.getElementById(teacherCoursesError.value ? 'att-quick-retry' : 'att-quick-course')?.focus();
  }
}

async function submitQuickAttend() {
  if (quickSubmitting.value) return;
  quickTimeError.value = '';
  if (!quickForm.value.studentClassId) {
    quickTimeError.value = '請選擇課程';
    return;
  }
  if (!quickForm.value.date) {
    quickTimeError.value = '請選擇上課日期';
    return;
  }
  if (quickForm.value.date < quickMinDate) {
    quickTimeError.value = '超出可補登範圍（14 天），請聯絡管理員補建';
    return;
  }
  if (quickForm.value.startTime >= quickForm.value.endTime) {
    quickTimeError.value = '結束時間須晚於開始時間';
    return;
  }

  // BUG-B fix: resolve StudentID from the selected course; required by backend.
  const selectedCourse = teacherCourses.value.find(
    c => String(c.ID || c.id) === String(quickForm.value.studentClassId)
  );
  const studentId = selectedCourse
    ? Number(selectedCourse.StudentID || selectedCourse.student_id || 0)
    : 0;
  if (!studentId) {
    quickTimeError.value = '缺少學生資訊，請重新選擇課程';
    return;
  }

  const scope = attendanceScope;
  const payload = {
    StudentID: studentId,
    StudentClassID: Number(quickForm.value.studentClassId),
    SessionDate: quickForm.value.date,
    StartTime: quickForm.value.startTime + ':00',
    EndTime: quickForm.value.endTime + ':00',
    Status: quickForm.value.status,
    mark_mode: 'arrival',
  };
  quickSubmitting.value = true;
  try {
    const token = await getToken();
    if (scope !== attendanceScope) return;
    const res = await fetch('/api/v1/attendance', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify(payload),
    });
    const result = await res.json().catch(() => ({}));
    if (scope !== attendanceScope) return;
    if (res.ok) {
      closeQuickAttend();
      quickForm.value.studentClassId = '';
      quickForm.value.date = localTodayYmd();
      quickForm.value.startTime = roundToHalfHour();
      quickForm.value.endTime = halfHourLater();
      quickForm.value.status = 'present';
      showDiscrepancyToast(withPoolNotice('已補建堂次並完成點名', result), 'success');
      fetchRecords();
    } else {
      quickTimeError.value = '補建失敗：' + (result.message || `HTTP ${res.status}`);
    }
  } catch (e) {
    if (scope === attendanceScope) quickTimeError.value = '補建失敗：網路錯誤';
  } finally {
    if (scope === attendanceScope) quickSubmitting.value = false;
  }
}

const getToken = async () => {
  const { data: { session } } = await supabase.auth.getSession();
  return session?.access_token;
};

const personOptions = computed(() =>
  studentList.value.map(s => ({ value: `student:${s.id}`, label: `${s.name}（學生）` }))
);

const stats = computed(() => {
  const list = records.value;
  return {
    total: list.length,
    present: list.filter(r => r.Status === 'present').length,
    late: list.filter(r => r.Status === 'late').length,
    absent: list.filter(r => r.Status === 'absent').length,
    excused: list.filter(r => r.Status === 'leave' || r.Status === 'excused').length,
  };
});

const markedSessionsCount = computed(() => {
  const ids = new Set(
    records.value
      .map((r) => Number(r?.ClassSessionID || 0))
      .filter((id) => id > 0)
  );
  return ids.size;
});

const filteredRecords = computed(() => {
  let list = records.value;
  if (searchName.value) {
    const q = searchName.value.toLowerCase();
    list = list.filter(r => (r.person_name || '').toLowerCase().includes(q));
  }
  if (filterStatus.value === 'self_study') {
    list = list.filter(r => r.Memo === 'self_study');
  } else if (filterStatus.value) {
    list = list.filter(r => r.Status === filterStatus.value && r.Memo !== 'self_study');
  }
  return list;
});

// 預設「到班」只用於送出，未點選前畫面不顯示為已記錄（避免像已完成）。
const pendingMarkTouched = ref({});

function setStatus(sessionId, status) {
  pendingMarkStatus.value = { ...pendingMarkStatus.value, [sessionId]: status };
  pendingMarkTouched.value = { ...pendingMarkTouched.value, [sessionId]: true };
}

function focusPendingList() {
  todayQuery.value = '';
  const list = document.querySelector('[data-guide="attendance-pending-list"]');
  list?.focus({ preventScroll: true });
  list?.scrollIntoView({ block: 'start' });
}

// --- API calls ---
const recordsDate = ref(localTodayYmd());
// Admin/Director default to today; recent 7 days remains available for review.
const recordsMode = ref('day');
const recordToday = ref(localTodayYmd());
const isRecordToday = computed(() => recordsMode.value === 'day' && recordsDate.value === recordToday.value);
const recordRange = computed(() => recordsMode.value === 'week' ? '最近 7 天'
  : isRecordToday.value ? '今日' : recordsDate.value || '所選日期');
const recordsNotice = ref('讀取中…');

let recordsRequest = 0;
const fetchRecords = async ({ background = false } = {}) => {
  const editing = () => background && records.value.some(row => row._editing || row._saving);
  if (editing()) return;
  const request = ++recordsRequest;
  recordToday.value = localTodayYmd();
  if (recordsMode.value === 'day' && (!recordsDate.value || recordsDate.value > recordToday.value)) {
    recordsNotice.value = recordsDate.value ? '請選擇今天或更早的日期' : '請選擇日期';
    return;
  }
  const scope = attendanceScope;
  const current = () => scope === attendanceScope && request === recordsRequest && !editing();
  try {
    const token = await getToken();
    if (!current()) return;
    if (!token) throw new Error('Missing session');
    const params = new URLSearchParams({ per_page: '200' });
    if (isTeacher.value) {
      // Teacher always queries a specific date (today by default, retroactive via date picker).
      params.set('date', recordsDate.value);
    } else {
      if (recordsMode.value === 'day') {
        params.set('date', recordsDate.value);
      } else {
        // 'week' mode: send explicit start/end so the backend window is fixed to
        // today-6 … today regardless of when the server's "now" is evaluated.
        const { start, end } = recentDaysRangeTaipei(7);
        params.set('start_date', start);
        params.set('end_date',   end);
      }
      if (props.branchId) params.set('branch_id', String(props.branchId));
    }
    const res = await fetch(`/api/v1/attendance?${params.toString()}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (!current()) return;
    if (res.ok) {
      const data = await res.json();
      if (!current()) return;
      if (!Array.isArray(data?.data)) throw new Error('Invalid records');
      fetchError.value = '';
      recordsNotice.value = recordPageComplete(data, params.get('date')) ? '' : '無法完整顯示';
      records.value = data.data.map(r => ({ ...r, _editing: false, _newStatus: r.Status, _saving: false }));
      if (!recordsNotice.value) lastRefresh.value = new Date().toLocaleTimeString('zh-TW');
    } else if (res.status === 403) {
      recordsNotice.value = '無法完整顯示';
      fetchError.value = '無此分校的存取權限，請確認分校設定';
    } else {
      recordsNotice.value = '無法完整顯示';
      fetchError.value = `載入出缺勤記錄失敗（HTTP ${res.status}），請重新整理`;
    }
  } catch (e) {
    if (!current()) return;
    recordsNotice.value = '無法完整顯示';
    fetchError.value = '無法更新出缺勤紀錄，請重新整理。';
  }
};

// Single API call for both todaySessionTotal and pendingSessions (fixes duplicate fetch)
const fetchPendingSessions = async () => {
  const request = ++pendingRequest;
  pendingLoadError.value = '';
  if (!isTeacher.value && !props.branchId) {
    pendingSessions.value = [];
    sessionStatusRows.value = [];
    reviewSessions.value = [];
    todaySessionTotal.value = 0;
    pendingLoading.value = false;
    return;
  }
  pendingLoading.value = true;
  // Keep the last action's result (批次完成／已核課／請假): every mark refetches this list right
  // after writing that message. Manual refresh and branch change clear it instead.
  let failureMessage = '載入待點名堂次失敗，請重新整理。';
  try {
    const token = await getToken();
    if (request !== pendingRequest) return;
    if (!token) {
      failureMessage = '請先登入後載入待點名堂次。';
      throw new Error(failureMessage);
    }
    const today = localTodayYmd();
    const qs = new URLSearchParams({ start: today, end: today, per_page: '500' });
    if (!isTeacher.value && props.branchId) qs.set('branch_id', String(props.branchId));

    const res = await fetch(`/api/v1/class-sessions?${qs}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });

    if (request !== pendingRequest) return;
    if (!res.ok) {
      failureMessage = res.status === 403 ? '無此分校的存取權限，請確認分校設定' : `載入待點名堂次失敗（HTTP ${res.status}），請重新整理`;
      throw new Error(failureMessage);
    }
    const json = await res.json();
    if (request !== pendingRequest) return;
    if (!Array.isArray(json?.data)) throw new Error('載入待點名堂次失敗，請重新整理。');
    const rows = json.data;

    if (today !== localTodayYmd() || rows.some(r => (r?.session_date ?? r?.SessionDate) !== today)) {
      failureMessage = '待點名資料不完整或課表日期與今天不符，請重新載入。';
      throw new Error(failureMessage);
    }
    const classified = classifyAttendanceSessionRows(rows);
    if (classified.incomplete || !reviewPageMatches(json, 1, rows.length) || json.last_page > 1) {
      pendingLoadError.value = '部分待點名資料不完整，請另核對今日課表。';
    }
    todaySessionTotal.value = classified.totalCount;
    reviewSessions.value = classified.pending.filter(r => r.subject_review_required);
    const pending = classified.pending.filter(r => !r.subject_review_required).map((r) => ({
      ...r,
      teacher_id: Number(r.teacher_id || (isTeacher.value ? props.userId : 0) || 0),
    }));
    sessionStatusRows.value = classified.statusRows;

    pendingSessions.value = pending;
    const next = {};
    pending.forEach(r => { next[r.class_session_id] = pendingMarkStatus.value[r.class_session_id] || 'present'; });
    pendingMarkStatus.value = next;
    pendingMarkTouched.value = Object.fromEntries(
      Object.entries(pendingMarkTouched.value).filter(([id]) => Object.hasOwn(next, id)),
    );
  } catch {
    if (request !== pendingRequest) return;
    pendingLoadError.value = failureMessage;
    todaySessionTotal.value = 0;
    pendingSessions.value = [];
    sessionStatusRows.value = [];
    reviewSessions.value = [];
  } finally {
    if (request === pendingRequest) pendingLoading.value = false;
  }
};

// Single-item submit with confirmation for non-present
const submitPendingMark = async (s, trigger) => {
  if (s.subject_review_required) return;
  const status = pendingMarkStatus.value[s.class_session_id] ?? 'present';

  if (status !== 'present' && status !== 'late') {
    markTrigger = trigger;
    markSection = trigger?.closest('[data-guide="attendance-pending-list"]');
    confirmDialog.title = `確認${statusLabelMap[status]}`;
    confirmDialog.body = `${s.student_name}（${s.start_time}–${s.end_time} ${s.subject_name}）\n狀態：${statusLabelMap[status]}\n${attendanceMarkConfirmHint(status)}`;
    confirmDialog.error = '';
    confirmDialog.onConfirm = () => doSubmitPendingMark(s, status);
    confirmDialog.visible = true;
    return;
  }

  await doSubmitPendingMark(s, status).catch(() => {});
};

function extractApiError(err) {
  if (err.errors) {
    const first = Object.values(err.errors)[0];
    if (Array.isArray(first) && first.length) return first[0];
  }
  return err.message || '伺服器沒有回應原因，請稍後再試';
}

async function doSubmitPendingMark(s, status) {
  if (marking(s.class_session_id)) return;
  const owner = statusEditOwner.value;
  const current = () => statusEditOwner.value === owner;
  pendingMarkMsg.value = '';
  pendingMarkSubmitting.value = { ...pendingMarkSubmitting.value, [s.class_session_id]: true };
  try {
    const token = await getToken();
    if (!current()) return;
    if (!token) {
      const msg = '請先登入';
      pendingMarkMsg.value = msg; pendingMarkMsgType.value = 'error';
      throw new Error(msg);
    }
    if (status === 'leave') {
      const failPending = (msg) => { if (current()) { pendingMarkMsg.value = msg; pendingMarkMsgType.value = 'error'; } };
      const shift = await leaveUnmarkedWithShift(s.class_session_id, token, failPending);
      if (!current()) return;
      if (shift === 'done') {
        retireMakeup(new Set([s.class_session_id]));
        pendingMarkMsg.value = `已請假並順延續約：${s.student_name}`;
        pendingMarkMsgType.value = 'success';
        trackAdoptionEvent('attendance_marked', props.branchId, { role: props.userRole, status });
        await Promise.all([fetchPendingSessions(), fetchRecords()]);
      }
      if (shift !== 'ordinary') return;
    }
    const res = await fetch('/api/v1/attendance', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({
        StudentID: s.student_id,
        StudentClassID: s.student_class_id,
        TeacherID: s.teacher_id || props.userId || null,
        ClassSessionID: s.class_session_id,
        Status: status,
        mark_mode: 'arrival',
      })
    });
    if (!current()) return;
    if (res.ok) {
      const json = await res.json().catch(() => ({}));
      if (!current()) return;
      if (matchesAttendanceReceipt(json, s, status)) retireMakeup(new Set([s.class_session_id]));
      const label = statusLabelMap[status] || status;
      if (status === 'leave' && json.leave_mode === 'monthly_bounded') {
        pendingMarkMsg.value = `已請假：${s.student_name}，月結日期區間不變，不補尾堂`;
      } else if (status === 'leave' && json.extended_end_date) {
        pendingMarkMsg.value = `已請假並順延：${s.student_name}，課程延至 ${json.extended_end_date}`;
      } else {
        pendingMarkMsg.value = `已核課：${s.student_name} ${label}`;
      }
      pendingMarkMsg.value = withPoolNotice(pendingMarkMsg.value, json);
      pendingMarkMsgType.value = 'success';
      trackAdoptionEvent('attendance_marked', props.branchId, { role: props.userRole, status });
      await Promise.all([fetchPendingSessions(), fetchRecords()]);
    } else {
      const err = await res.json().catch(() => ({}));
      if (!current()) return;
      let msg;
      if (res.status === 428 && err.code === 'PASSWORD_CHANGE_REQUIRED') {
        msg = '請先至帳號設定變更密碼後再操作';
      } else if (res.status === 403) {
        msg = err.message === 'Forbidden' ? '無此課程的操作權限（非授課或代課老師）' : (err.message || '權限不足');
      } else {
        msg = extractApiError(err);
      }
      pendingMarkMsg.value = '核課失敗：' + msg;
      pendingMarkMsgType.value = 'error';
      throw new Error(msg);
    }
  } catch (e) {
    if (!current()) return;
    if (!pendingMarkMsg.value) {
      pendingMarkMsg.value = '核課失敗：網路錯誤';
      pendingMarkMsgType.value = 'error';
    }
    throw e;
  } finally {
    pendingMarkSubmitting.value = { ...pendingMarkSubmitting.value, [s.class_session_id]: false };
  }
}

// Batch mark all selected as "present" using the backend batch API
// Resolves true only when every selected session was marked; failed rows stay selected for retry.
// Both controls use the same guard, including after a selection or layout change remounts a button.
const batchSubmitting = ref(false);
const batchFeedback = ref('');
const submittedSessions = ref(new Set());
// A finished scheduled lesson can be visible in both lists. Key the lock to the lesson.
function marking(sessionId) {
  return !!pendingMarkSubmitting.value[sessionId] || (batchSubmitting.value && submittedSessions.value.has(sessionId));
}

function retireMakeup(ids) {
  const before = makeupSessions.value.length;
  const remaining = makeupSessions.value.filter(row => !ids.has(row.class_session_id));
  if (before === remaining.length) {
    if (ids.size && makeupLoading.value) fetchMakeupSessions({ append: makeupLoaded.value, keepNotice: true });
    return;
  }
  // An earlier page request still used the offsets before this write.
  ++makeupRequest;
  makeupLoading.value = false;
  makeupSessions.value = remaining;
  makeupTotal.value = Math.max(0, makeupTotal.value - (before - remaining.length));
  for (const id of ids) delete makeupMarkStatus.value[id];
}

function retirePending(id, unverified = false) {
  if (!pendingSessions.value.some(row => row.class_session_id === id)) {
    if (!pendingLoading.value) return;
    if (!unverified) return void fetchPendingSessions();
  }
  if (pendingLoading.value) {
    pendingRequest++;
    pendingLoading.value = false;
  }
  pendingSessions.value = pendingSessions.value.filter(row => row.class_session_id !== id);
  if (unverified) pendingLoadError.value = '補登結果尚未確認，請先查詢出缺勤紀錄。';
}

const batchLocked = computed(() => batchSubmitting.value || selection.keys.some(id => pendingMarkSubmitting.value[id]));
const batchButtonLabel = computed(() => {
  if (batchSubmitting.value) return '送出中…';
  return selection.keys.every(id => submittedSessions.value.has(id)) ? batchFeedback.value : '';
});
const queueBatchButton = ref(null);
const stickyBatchButton = ref(null);
const refreshButton = ref(null);
const batchButtonAttrs = computed(() => ({
  'aria-disabled': batchLocked.value || undefined,
  'aria-busy': batchSubmitting.value || undefined,
}));
const feedbackDuration = ref(1600);
const feedbackTimeout = useTimeoutFn(() => { batchFeedback.value = ''; }, feedbackDuration, { immediate: false });

async function submitSelectedSessions(event) {
  if (batchLocked.value || !selection.count) return;
  const scope = attendanceScope;
  const fromSticky = event.currentTarget === stickyBatchButton.value?.$el;
  submittedSessions.value = new Set(selection.keys);
  feedbackTimeout.stop();
  batchFeedback.value = '';
  batchSubmitting.value = true;
  try {
    const ok = await batchMarkAllPresent(scope);
    if (scope !== attendanceScope) return;
    if (typeof ok === 'boolean') {
      batchFeedback.value = ok ? '已到班' : '未完成';
      feedbackDuration.value = ok ? 1600 : 3200;
      feedbackTimeout.start();
    }
  } finally {
    if (scope !== attendanceScope) return;
    batchSubmitting.value = false;
    await nextTick();
    if (scope === attendanceScope && document.activeElement === document.body) {
      const preferred = fromSticky ? stickyBatchButton : queueBatchButton;
      const alternate = fromSticky ? queueBatchButton : stickyBatchButton;
      const target = [preferred, alternate, refreshButton].map(button => button.value?.$el).find(el => el?.getClientRects().length);
      target?.focus({ preventScroll: true });
    }
  }
}

async function batchMarkAllPresent(scope) {
  if (scope !== attendanceScope || selection.count === 0) return;
  const branchId = props.branchId;
  batchResults.value = [];
  pendingMarkMsg.value = '';
  try {
    const sessionMap = {};
    pendingSessions.value.forEach(s => { sessionMap[s.class_session_id] = s; });

    const items = selection.keys.map(id => {
      const s = sessionMap[id];
      return {
        ClassSessionID: id,
        StudentID: s.student_id,
        StudentClassID: s.student_class_id,
        TeacherID: s.teacher_id || props.userId || null,
        Status: 'present',
        mark_mode: 'arrival',
      };
    });

    const token = await getToken();
    if (scope !== attendanceScope) return;
    if (!token) { pendingMarkMsg.value = '請先登入'; pendingMarkMsgType.value = 'error'; return; }

    const res = await fetch('/api/v1/attendance/batch-mark', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({ items }),
    });

    const json = await res.json().catch(() => ({}));

    if (scope !== attendanceScope) return;
    if (json.results) {
      batchResults.value = json.results.map(r => ({
        ...r,
        student_name: sessionMap[r.class_session_id]?.student_name || '',
        error: r.success ? '' : (r.data?.message || '未知錯誤'),
      }));
    }

    if (json.success_count > 0) {
      retireMakeup(new Set((json.results || []).filter(r => r.success === true && sessionMap[r.class_session_id])
        .map(r => Number(r.class_session_id))));
      pendingMarkMsg.value = `批次完成：${json.success_count} 成功` + (json.fail_count > 0 ? `，${json.fail_count} 失敗` : '');
      pendingMarkMsgType.value = json.fail_count > 0 ? 'error' : 'success';
      trackAdoptionEvent('attendance_batch_marked', branchId, { count: json.success_count, role: props.userRole });
    } else {
      pendingMarkMsg.value = '批次送出失敗';
      pendingMarkMsgType.value = 'error';
    }

    // Marked sessions leave the pending list on refetch, which drops them from the selection.
    await Promise.all([fetchPendingSessions(), fetchRecords()]);
    if (scope !== attendanceScope) return;
    return json.success_count > 0 && !json.fail_count;
  } catch (e) {
    if (scope !== attendanceScope) return;
    pendingMarkMsg.value = '批次送出失敗：網路錯誤';
    pendingMarkMsgType.value = 'error';
    return false;
  }
}

function clearMakeupRows() {
  makeupSessions.value = [];
  makeupTotal.value = 0;
  makeupStride = makeupPageSize;
  makeupHasMore.value = false;
  makeupLoaded.value = false;
  makeupMarkStatus.value = {};
}

let makeupRequest = 0;
// Never reuse visible rows or selections outside the scope that produced them.
watch([() => props.branchId, () => props.userRole, () => props.userId, makeupStartDate, makeupEndDate], () => {
  ++makeupRequest;
  makeupLoading.value = false;
  makeupReadError.value = '';
  makeupMsg.value = '';
  clearMakeupRows();
}, { flush: 'sync' });

const fetchMakeupSessions = async ({ append = false, keepNotice = false } = {}) => {
  const request = ++makeupRequest;
  const scope = attendanceScope;
  const start = makeupStartDate.value;
  const end = makeupEndDate.value;
  const current = () => request === makeupRequest && scope === attendanceScope;
  makeupReadError.value = '';
  if (!append && !keepNotice) makeupMsg.value = '';
  if (!append) clearMakeupRows();
  const previous = append ? { rows: makeupSessions.value, stride: makeupStride, total: makeupTotal.value } : null;
  if (!isTeacher.value && !props.branchId) return;
  if (!start || !end || start > end) {
    makeupReadError.value = '請確認起始和結束日期。';
    return;
  }
  makeupLoading.value = true;
  try {
    const token = await getToken();
    if (!current()) return;
    if (!token) { makeupReadError.value = '請先登入後再查詢。'; return; }
    const qs = new URLSearchParams({
      start_date: start, end_date: end, per_page: String(makeupPageSize), page: String(nextMakeupPage(previous)),
    });
    if (props.branchId) qs.set('branch_id', String(props.branchId));
    const res = await fetch(`/api/v1/attendance/ended-sessions?${qs}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (!current()) return;
    if (!res.ok) {
      makeupReadError.value = res.status === 403 ? '無此分校的存取權限' : '待補點名暫時無法讀取，請重新查詢。';
      return;
    }
    const json = await res.json().catch(() => null);
    if (!current()) return;
    const result = readMakeupPage(json, previous, start, end);
    if (!result) {
      makeupReadError.value = '待補點名資料不完整，請重新查詢。';
      return;
    }
    const choices = Object.fromEntries(result.additions.map(row => [row.class_session_id, '']));
    makeupMarkStatus.value = { ...makeupMarkStatus.value, ...choices };
    makeupSessions.value = result.rows;
    makeupStride = result.stride;
    makeupTotal.value = result.total;
    makeupHasMore.value = result.hasMore;
    makeupLoaded.value = true;
    if (result.refilled && result.hasMore) await fetchMakeupSessions({ append: true });
  } catch {
    if (current()) makeupReadError.value = '待補點名暫時無法讀取，請重新查詢。';
  } finally {
    if (request === makeupRequest) {
      makeupLoading.value = false;
      if (makeupReadError.value) clearMakeupRows();
    }
  }
};

const submitMakeupMark = async (s) => {
  if (s.subject_review_required) return;
  makeupMsg.value = '';
  const status = makeupMarkStatus.value[s.class_session_id];
  if (!status) { makeupMsg.value = '請先選擇點名狀態'; makeupMsgType.value = 'error'; return; }
  const owns = () => makeupSessions.value.includes(s);
  function requireReview() {
    ++makeupRequest;
    makeupLoading.value = false;
    retirePending(s.class_session_id, true);
    clearMakeupRows();
    makeupMsg.value = '補登結果尚未確認，請先查詢待補點名和出缺勤紀錄，不要重複送出。';
    makeupMsgType.value = 'error';
  }
  if (makeupLoading.value || !owns() || marking(s.class_session_id)) return;
  makeupMarkSubmitting.value = { ...makeupMarkSubmitting.value, [s.class_session_id]: true };
  let sent = false;
  try {
    const token = await getToken();
    if (!owns()) return;
    if (!token) { makeupMsg.value = '請先登入'; makeupMsgType.value = 'error'; return; }
    if (status === 'leave') {
      const shift = await leaveUnmarkedWithShift(s.class_session_id, token, (msg) => {
        if (owns()) { makeupMsg.value = msg; makeupMsgType.value = 'error'; }
      }, owns);
      if (!owns()) return;
      if (shift === 'done') {
        makeupMsg.value = `已補登請假並順延續約：${s.student_name}`;
        makeupMsgType.value = 'success';
        retireMakeup(new Set([s.class_session_id]));
        retirePending(s.class_session_id);
        fetchRecords();
      }
      if (shift !== 'ordinary') return;
    }
    sent = true;
    const res = await fetch('/api/v1/attendance', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({
        StudentID: s.student_id,
        StudentClassID: s.student_class_id,
        TeacherID: s.teacher_id || null,
        ClassSessionID: s.class_session_id,
        Status: status,
      })
    });
    if (!owns()) return;
    if (res.status >= 500 || res.status === 408) return requireReview();
    if (res.ok) {
      const json = await res.json().catch(() => ({}));
      if (!owns()) return;
      if (!matchesAttendanceReceipt(json, s, status)) return requireReview();
      const label = statusLabelMap[status] || status;
      if (status === 'leave' && json.leave_mode === 'monthly_bounded') {
        makeupMsg.value = `已補登請假：${s.student_name}，月結日期區間不變，不補尾堂`;
      } else if (status === 'leave' && json.extended_end_date) {
        makeupMsg.value = `已補登請假並順延：${s.student_name}，課程延至 ${json.extended_end_date}`;
      } else {
        makeupMsg.value = `已補登：${s.student_name} ${label}`;
      }
      makeupMsg.value = withPoolNotice(makeupMsg.value, json);
      makeupMsgType.value = 'success';
      retireMakeup(new Set([s.class_session_id]));
      retirePending(s.class_session_id);
      fetchRecords();
    } else {
      const err = await res.json().catch(() => ({}));
      if (!owns()) return;
      let msg;
      const staleKeywords = ['找不到可請假的堂次', '課程尚無堂次可請假', '該堂已完成請假登記', '已完成堂次不可請假', 'Attendance already recorded'];
      const errText = err.message || '';
      const isStale = (res.status === 422 || res.status === 409) && staleKeywords.some(k => errText.includes(k));
      if (res.status === 428 && err.code === 'PASSWORD_CHANGE_REQUIRED') {
        msg = '請先至帳號設定變更密碼後再操作';
      } else if (res.status === 403) {
        msg = err.message === 'Forbidden' ? '無此課程的操作權限（非授課或代課老師）' : (err.message || '權限不足');
      } else if (isStale) {
        msg = '此堂次狀態已變更，請重新核對清單';
      } else {
        msg = extractApiError(err);
      }
      makeupMsg.value = '補登失敗：' + msg;
      makeupMsgType.value = 'error';
      if (isStale) {
        fetchMakeupSessions({ keepNotice: true });
      }
    }
  } catch (e) {
    if (sent && owns()) return requireReview();
    if (owns() && !makeupMsg.value) {
      makeupMsg.value = '補登失敗：網路錯誤';
      makeupMsgType.value = 'error';
    }
  } finally {
    makeupMarkSubmitting.value = { ...makeupMarkSubmitting.value, [s.class_session_id]: false };
  }
};

let statusFocusReturn = null;

async function toggleRecordEditor(record, editing, button) {
  const row = button.closest('tr');
  record._editError = '';
  record._newStatus = record.Status;
  record._editing = editing;
  await nextTick();
  row?.querySelector(editing ? 'select' : '[data-edit-status]')?.focus();
}

function restoreStatusPosition(source) {
  if (statusFocusReturn !== source || source.scope !== statusEditOwner.value) return;
  const edit = document.querySelector(`[data-edit-status="${CSS.escape(String(source.record.id))}"]`);
  const target = source.record._editing && source.trigger.isConnected ? source.trigger : edit || recordStatusFilter.value;
  if (!target || target.disabled) return;
  target.focus();
  statusFocusReturn = null;
}

function onStatusConfirmClosed(event) {
  const source = statusFocusReturn;
  if (!source || source.scope !== statusEditOwner.value) return;
  event.preventDefault();
  if (!source.record._saving) restoreStatusPosition(source);
}

async function undoRecordLeave(record, trigger) {
  const sessionId = record.ClassSessionID;
  if (!sessionId || record.retro_leave_without_sign_in || !isDirectorOrAdmin.value || pendingLeaveUndos.value.has(sessionId)) return;
  const branch = props.branchId;
  const role = props.userRole;
  pendingLeaveUndos.value.add(sessionId);
  const source = { record, trigger, scope: statusEditOwner.value };
  const viewErrors = undoErrorsBySession.value;
  const owns = () => source.scope === statusEditOwner.value && viewErrors === undoErrorsBySession.value
    && records.value.some(row => row.ClassSessionID === sessionId && !row.retro_leave_without_sign_in
      && ['leave', 'excused', 'leave_requested'].includes(row.Status));
  statusFocusReturn = source;
  undoLeaveMessage.value = '';
  viewErrors.delete(sessionId);
  record._saving = true;
  try {
    const json = await undoLeaveWithPreview({
      sessionId, getToken, owns, ask: confirmOwnedLeave,
      label: [record.person_name, record.subject_name, formatRecordDate(record.SignInDT), formatTime(record.SignInDT)].filter(Boolean).join(' · '),
    });
    // After a committed write, refresh the original campus even if the user switched away and back.
    if (!json || props.branchId !== branch || props.userRole !== role) return;
    const sameView = owns();
    records.value = records.value.filter(row => row.id !== record.id);
    if (sameView) undoLeaveMessage.value = json.message || '已取消請假，堂次恢復為未上。';
    await Promise.all([fetchRecords(), fetchPendingSessions(), fetchMakeupSessions()]);
  } catch (error) {
    if (owns()) viewErrors.set(sessionId, { message: error?.message || '連線失敗，請稍後再試。', canRequestReview: !!error?.canRequestReview });
  } finally {
    pendingLeaveUndos.value.delete(sessionId);
    record._saving = false;
    await nextTick();
    if (document.activeElement === document.body || document.activeElement === trigger) restoreStatusPosition(source);
  }
}

async function saveStatusFromRow(record, trigger) {
  const source = { record, trigger, scope: statusEditOwner.value };
  statusFocusReturn = source;
  await saveStatusEdit(record);
  await nextTick();
  if (document.activeElement?.closest('[role="alertdialog"]')) return;
  if (document.activeElement === document.body || document.activeElement === trigger) restoreStatusPosition(source);
  else if (statusFocusReturn === source) statusFocusReturn = null;
}

const saveStatusEdit = async (record) => {
  if (record._saving) return;
  if (record._newStatus === record.Status) { record._editing = false; return; }
  const context = { owner: statusEditOwner.value, branch: props.branchId, role: props.userRole,
    session: record.ClassSessionID, course: record.StudentClassID, status: record.Status, nextStatus: record._newStatus };
  const ownsEdit = () => records.value.includes(record) && record._editing && statusEditOwner.value === context.owner && props.branchId === context.branch
    && props.userRole === context.role && record.ClassSessionID === context.session
    && record.StudentClassID === context.course && record.Status === context.status && record._newStatus === context.nextStatus;
  record._saving = true;
  record._editError = '';
  try {
    const token = await getToken();
    if (!ownsEdit()) return;
    if (!token) {
      record._editError = '工作階段已失效，請重新登入後再試。';
      return;
    }
    if (!record.ClassSessionID) {
      record._editError = '此記錄缺少堂次關聯，無法修改狀態';
      record._saving = false;
      return;
    }

    if (record._newStatus === 'leave') {
      leaveBlockers.value = [];
      const isAttended = ['present', 'late'].includes(String(record.Status || '').toLowerCase());
      if (!isAttended) {
        const plan = await previewSuccessorLeave({ role: context.role, sessionId: context.session, token });
        if (!ownsEdit()) return;
        if (plan) {
          const effects = successorImpactItems(plan).join('\n');
          if (!plan.eligible) {
            leaveBlockers.value = plan.blockers;
            leaveBlockerDate.value = plan.leave_session.date || '';
            return;
          }
          if (!await confirmSuccessorLeave(effects)) return;
          if (!ownsEdit()) return;
          await applySuccessorLeave(plan, { token });
          if (!ownsEdit()) return;
          record.Status = 'leave';
          record.status_label = '請假';
          record._editing = false;
          pendingMarkMsg.value = '請假與續約順延已完成';
          pendingMarkMsgType.value = 'success';
          await Promise.all([fetchPendingSessions(), fetchRecords()]);
          return;
        }
      }
      const scheduleImpact = '月結課程維持原日期區間，不自動補課。按堂計算的課程會在尾端補回一堂。';
      const confirmMsg = isAttended
        ? `將作廢這堂的出缺勤及評量紀錄，沖回堂數。\n${scheduleImpact}`
        : scheduleImpact;
      const accepted = await confirmOwnedLeave({
        title: isAttended ? '將已到班紀錄改為補請假？' : '將這堂課改為請假？',
        message: confirmMsg,
        confirmLabel: isAttended ? '確認補請假' : '確認請假',
        danger: isAttended,
      });
      if (!accepted || !ownsEdit()) return;

      let res;
      if (isAttended) {
        const sessionDate = String(record.SignInDT || '').slice(0, 10);
        res = await fetch('/api/v1/schedules/retro-leave', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': `Bearer ${token}` },
          body: JSON.stringify({
            student_course_id: record.StudentClassID,
            class_session_id: record.ClassSessionID,
            session_date: sessionDate,
            reason: '出缺勤頁補請假',
          }),
        });
      } else {
        res = await fetch('/api/v1/schedules/leave-by-session', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': `Bearer ${token}` },
          body: JSON.stringify({ class_session_id: record.ClassSessionID }),
        });
      }

      const json = await res.json().catch(() => ({}));
      if (!ownsEdit()) return;
      if (res.ok) {
        record.Status = 'leave';
        record.status_label = '請假';
        record._editing = false;
        const monthly = json.leave_mode === 'monthly_bounded';
        const endDate = !monthly && json.extended_end_date ? `，課程延至 ${json.extended_end_date}` : '';
        pendingMarkMsg.value = isAttended
          ? (monthly ? '補請假完成：本堂已標記請假，月結日期區間不變，未補尾' : `補請假完成，堂數已沖回${endDate}`)
          : (monthly ? '已請假（月結日期區間不變，不補尾堂）' : `已請假（未來日期不變，已補尾堂）${endDate}`);
        pendingMarkMsgType.value = 'success';
        await Promise.all([fetchPendingSessions(), fetchRecords()]);
      } else {
        record._editError = '請假失敗：' + httpFailureMessage(res.status, json);
      }
      return;
    }

    const statusMap = { present: 'attended', late: 'late', absent: 'absent' };
    const csStatus = statusMap[record._newStatus] || 'attended';
    const res = await fetch(`/api/v1/class-sessions/${record.ClassSessionID}`, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({ status: csStatus }),
    });
    if (!ownsEdit()) return;
    if (res.ok) {
      record.Status = record._newStatus;
      record.status_label = { present: '到班', late: '遲到', absent: '缺席' }[record._newStatus] || record._newStatus;
      record._editing = false;
      // TD-005: re-fetch so si.Status from DB is in sync (avoids 30s rollback)
      await fetchRecords();
    } else {
      const err = await res.json().catch(() => ({}));
      if (ownsEdit()) record._editError = '修改失敗：' + httpFailureMessage(res.status, err);
    }
  } catch (e) {
    if (ownsEdit()) record._editError = '修改失敗：' + (e?.message || '網路錯誤');
  } finally {
    record._saving = false;
  }
};

const submitManual = async () => {
  if (dirSubmitting.value) return;
  const generation = studentListGeneration;
  manualMsg.value = '';
  if (!personOptions.value.some(option => option.value === manualForm.value.personKey)) {
    manualMsg.value = '請選擇人員';
    manualMsgType.value = 'error';
    return;
  }
  const [personType, personIdStr] = manualForm.value.personKey.split(':');
  const personId = parseInt(personIdStr);
  const signInDT = `${manualForm.value.date} ${manualForm.value.time}:00`;
  dirSubmitting.value = true;
  try {
    const token = await getToken();
    if (generation !== studentListGeneration) return;
    const res = await fetch('/api/v1/attendance', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({
        PersonType: personType,
        PersonID: personId,
        SignInDT: signInDT,
        Status: manualForm.value.status,
        Memo: manualForm.value.memo
      })
    });
    const data = await res.json().catch(() => ({}));
    if (generation !== studentListGeneration) return;
    if (res.ok) {
      manualMsg.value = withPoolNotice(`已登記：${data.person_name || ''}`, data);
      manualMsgType.value = 'success';
      manualForm.value.personKey = '';
      manualForm.value.memo = '';
      fetchRecords();
    } else {
      manualMsg.value = '登記失敗：' + httpFailureMessage(res.status, data);
      manualMsgType.value = 'error';
    }
  } catch {
    if (generation !== studentListGeneration) return;
    manualMsg.value = '登記失敗：網路錯誤';
    manualMsgType.value = 'error';
  } finally {
    dirSubmitting.value = false;
  }
};

let swipeRead = 0;
const fetchPending = async () => {
  const request = ++swipeRead;
  const scope = attendanceScope;
  const campus = props.branchId;
  if (isTeacher.value || !campus) { pendingSwipes.value = []; return; }
  try {
    const token = await getToken();
    if (!token) return;
    if (scope !== attendanceScope) return;
    const res = await fetch(`/api/v1/pending-swipes?campus_id=${encodeURIComponent(campus)}`, { headers: { 'Authorization': `Bearer ${token}` } });
    if (res.ok) {
      const data = await res.json();
      if (request === swipeRead && scope === attendanceScope && !isTeacher.value) pendingSwipes.value = data.data || data || [];
    }
  } catch (e) { console.error('fetchPending', e); }
};

let studentListGeneration = 0;
const fetchStudents = async () => {
  const generation = ++studentListGeneration;
  if (isTeacher.value) { studentList.value = []; return; }
  const campus = props.branchId;
  try {
    const token = await getToken();
    if (!token) return;
    const res = await fetch(`/api/v1/students?per_page=500&branch_id=${campus || ''}`, { headers: { 'Authorization': `Bearer ${token}` } });
    if (res.ok) {
      const data = await res.json();
      if (generation !== studentListGeneration || campus !== props.branchId) return;
      studentList.value = data.data || data || [];
    }
  } catch (e) { console.error('fetchStudents', e); }
};

const dismissSwipe = ref(null);
const swipeSaving = ref(false);
const swipeError = ref('');
let swipeTrigger;
let swipeTable;

function openSwipeDialog(swipe, trigger) {
  swipeTrigger = trigger;
  swipeTable = trigger.closest('table');
  swipeError.value = '';
  dismissSwipe.value = swipe;
}

function restoreSwipeFocus(event) {
  event.preventDefault();
  const remaining = swipeTable?.isConnected && swipeTable.querySelector('button');
  const target = swipeTrigger?.isConnected ? swipeTrigger : remaining || refreshButton.value?.$el;
  target?.focus();
}

function onSwipeDialogOpen(open) {
  if (!open) queueMicrotask(() => {
    if (!swipeSaving.value) dismissSwipe.value = null;
  });
}

async function submitDismissSwipe() {
  const swipe = dismissSwipe.value;
  if (!swipe || swipeSaving.value || isTeacher.value) return;
  const scope = attendanceScope;
  swipeSaving.value = true;
  swipeError.value = '';
  try {
    const token = await getToken();
    if (scope !== attendanceScope || isTeacher.value) return;
    if (!token) throw new Error();
    const res = await fetch(`/api/v1/pending-swipes/${swipe.id}`, { method: 'DELETE', headers: { Authorization: `Bearer ${token}` } });
    if (scope !== attendanceScope) return;
    if (!res.ok) throw new Error();
    pendingSwipes.value = pendingSwipes.value.filter(row => row.id !== swipe.id);
    dismissSwipe.value = null;
    fetchPending();
  } catch {
    if (scope === attendanceScope) swipeError.value = '無法忽略這筆刷卡紀錄，請再試一次。';
  } finally {
    if (scope === attendanceScope) swipeSaving.value = false;
  }
}

const refreshAll = () => {
  fetchError.value = '';
  pendingMarkMsg.value = '';
  batchResults.value = [];
  fetchRecords();
  fetchPendingSessions();
  fetchMyDiscrepanciesMap();
  if (!isTeacher.value) fetchPending();
};

// ── Schedule-discrepancy reporting (課表出入回報) ────────────────────
// Map of class_session_id → most recent active/resolved discrepancy authored by this user.
// Drives the "已回報" badge and the duplicate-guard behaviour on the report button.
const discrepancyMap = ref({});
const discrepancyTones = { pending: 'warning', resolved: 'success' };
let discrepancyRequest = 0;
const discrepancyModal = reactive({
  visible: false,
  mode: 'session',         // 'session' | 'missing'
  sessionId: null,
  sessionContext: null,
  existing: null,
  branchId: null,          // session's own campus — overrides currentBranch for cross-campus teachers
});
const discrepancyToast = reactive({ visible: false, text: '', tone: 'success' });
let toastTimer = null;

function showDiscrepancyToast(text, tone = 'success') {
  if (toastTimer) clearTimeout(toastTimer);
  discrepancyToast.text = text;
  discrepancyToast.tone = tone;
  discrepancyToast.visible = true;
  toastTimer = setTimeout(() => { discrepancyToast.visible = false; }, 3000);
}

async function fetchMyDiscrepanciesMap() {
  const request = ++discrepancyRequest;
  if (!isTeacher.value && !props.branchId) return;
  try {
    const branchId = props.branchId ? Number(props.branchId) : null;
    const resp = await fetchMyDiscrepancies({ branchId, perPage: 100 });
    if (request !== discrepancyRequest) return;
    const rows = Array.isArray(resp?.data) ? resp.data : [];
    const map = {};
    rows.forEach((r) => {
      const sid = Number(r?.class_session_id || 0);
      if (!sid) return;
      // Only the most recent active report (pending/acknowledged/resolved) per session.
      // Withdrawn / archived reports should not block a new report.
      if (r.status === 'withdrawn' || r.archived_at) return;
      const existing = map[sid];
      const created = new Date(r.created_at || 0).getTime();
      if (!existing || created > new Date(existing.created_at || 0).getTime()) {
        map[sid] = r;
      }
    });
    discrepancyMap.value = map;
  } catch (e) {
    console.warn('fetchMyDiscrepanciesMap', e);
  }
}

const pendingReportWrites = reactive(new Set());

function reportWriteKey(sessionId) {
  return sessionId ? `lesson-${sessionId}` : `missing-${props.branchId || 0}`;
}

async function performDiscrepancyWrite(request) {
  const key = reportWriteKey(discrepancyModal.sessionId);
  const scope = attendanceScope;
  const branch = props.branchId;
  pendingReportWrites.add(key);
  try {
    const result = await request();
    if (scope !== attendanceScope && branch === props.branchId && pendingReportWrites.has(key)) {
      // The original dialog was unmounted during the campus switch. Keep the confirmed
      // result visible even if the subsequent list refresh fails.
      const report = result?.discrepancy || result?.existing;
      if (report?.class_session_id) {
        discrepancyRequest++;
        if (report.status === 'withdrawn') delete discrepancyMap.value[report.class_session_id];
        else discrepancyMap.value[report.class_session_id] = report;
      }
      await fetchMyDiscrepanciesMap();
    }
    return result;
  } finally {
    pendingReportWrites.delete(key);
  }
}

function getSessionDiscrepancy(sessionId) {
  return discrepancyMap.value[Number(sessionId) || 0] || null;
}

function openReportModalForSession(session, event) {
  discrepancyModal.trigger = event?.currentTarget;
  const existing = getSessionDiscrepancy(session.class_session_id);
  discrepancyModal.mode = 'session';
  discrepancyModal.sessionId = session.class_session_id;
  discrepancyModal.branchId = session.branch_id || null;
  discrepancyModal.sessionContext = {
    date: session.session_date || localTodayYmd(),
    time: `${session.start_time || ''}${session.end_time ? '–' + session.end_time : ''}`,
    subject: session.subject_name || '',
    student: session.student_name || '',
  };
  discrepancyModal.existing = existing;
  discrepancyModal.visible = true;
}

function openReportModalMissing(event) {
  discrepancyModal.trigger = event?.currentTarget;
  discrepancyModal.mode = 'missing';
  discrepancyModal.sessionId = null;
  discrepancyModal.sessionContext = null;
  discrepancyModal.existing = null;
  discrepancyModal.branchId = null;
  discrepancyModal.visible = true;
}

function closeDiscrepancyModal() {
  discrepancyModal.visible = false;
}

function onDiscrepancySubmitted(result) {
  // Server returns { duplicate: bool, discrepancy | existing }
  const record = result?.discrepancy || result?.existing || null;
  if (record && record.class_session_id) {
    discrepancyMap.value = { ...discrepancyMap.value, [Number(record.class_session_id)]: record };
  }
  if (result?.duplicate) {
    showDiscrepancyToast('此堂次已有待處理回報', 'info');
  } else {
    showDiscrepancyToast('已送出回報，主任會盡快處理', 'success');
  }
  closeDiscrepancyModal();
  // Refresh map to pick up reports that don't have a class_session_id (missing_session case).
  fetchMyDiscrepanciesMap();
}

function onDiscrepancyWithdrawn(result) {
  discrepancyRequest++;
  const existing = discrepancyModal.existing;
  const sid = Number(result?.discrepancy?.class_session_id || existing?.class_session_id || 0);
  if (sid) {
    const next = { ...discrepancyMap.value };
    delete next[sid];
    discrepancyMap.value = next;
  }
  showDiscrepancyToast('已撤銷回報', 'success');
  closeDiscrepancyModal();
}

function discrepancyBadgeLabel(disc) {
  if (!disc) return '';
  return DISCREPANCY_STATUS_LABELS[disc.status] || '已回報';
}

const formatTime = (dt) => {
  if (!dt) return '—';
  try {
    const d = new Date(dt);
    return d.toLocaleTimeString('zh-TW', { hour: '2-digit', minute: '2-digit' });
  } catch { return dt; }
};

const formatRecordDate = (dt) => {
  if (!dt) return '—';
  try {
    const d = new Date(dt);
    return d.toLocaleDateString('zh-TW', {
      month: '2-digit',
      day: '2-digit',
      weekday: 'short',
    });
  } catch { return String(dt).slice(0, 10) || '—'; }
};

const maskRfid = (rfid) => {
  if (rfid == null || rfid === '') return '—';
  const id = String(rfid);
  return id.length <= 4 ? '****' : id.slice(0, 2) + '****' + id.slice(-2);
};

const recordStatusTones = { present: 'success', late: 'warning', leave: 'neutral', excused: 'neutral', absent: 'danger' };

const reasonLabel = (reason) => {
  const map = {
    unknown_rfid: '未綁定卡片', student_not_found: '查無此學生',
    campus_mismatch: '分校不符', no_session: '無排課',
    no_match_in_window: '無匹配時段', ambiguous_session: '多堂課衝突'
  };
  return map[reason] || reason;
};

onMounted(() => {
  document.addEventListener('keydown', handleEsc);
  fetchRecords();
  fetchPendingSessions();
  fetchMakeupSessions();
  fetchMyDiscrepanciesMap();
  if (!isTeacher.value) {
    fetchPending();
    fetchStudents();
  } else {
    fetchTeacherCourses();
  }
  refreshTimer = setInterval(() => {
    quietly(() => fetchRecords({ background: true }), fetchPendingSessions, !isTeacher.value && fetchPending);
  }, 30000);
});

function handleEsc(e) {
  if (e.key !== 'Escape') return;
  if (deleteDialog.visible) closeDeleteDialog();
  else if (convertModal.visible) closeConvertModal();
}

onBeforeUnmount(() => {
  pendingReportWrites.clear();
  discrepancyRequest++;
  attendanceScope++;
  pendingRequest++;
  makeupRequest++;
  clearMakeupRows();
  if (refreshTimer) clearInterval(refreshTimer);
  document.removeEventListener('keydown', handleEsc);
});

watch([recordsDate, recordsMode, () => props.branchId, () => props.userRole, () => props.userId], () => {
  recordsNotice.value = '讀取中…';
  lastRefresh.value = '';
  fetchError.value = '';
  undoLeaveMessage.value = '';
  undoErrorsBySession.value = new Map();
  records.value = [];
  recordsRequest++;
  if (statusFocusReturn) {
    statusFocusReturn = null;
    cancelLeaveConfirmation();
  }
}, { flush: 'sync' });

watch([() => props.branchId, () => props.userRole, () => props.userId], () => {
  confirmDialog.visible = false;
  confirmDialog.onConfirm = null;
  closeDiscrepancyModal();
  discrepancyMap.value = {};
  discrepancyToast.visible = false;
  attendanceScope++;
  pendingSwipes.value = [];
  dismissSwipe.value = null;
  swipeSaving.value = false;
  quickSubmitting.value = false;
  quickAttendOpen.value = false;
  quickForm.value.studentClassId = '';
  quickTimeError.value = '';
  batchSubmitting.value = false;
  feedbackTimeout.stop();
  batchFeedback.value = '';
  submittedSessions.value = new Set();
  findToday.value = false;
  todayQuery.value = '';
  selection.clear();
  records.value = [];
  pendingSessions.value = [];
  sessionStatusRows.value = [];
  reviewSessions.value = [];
  pendingMarkStatus.value = {};
  pendingMarkTouched.value = {};
  pendingMarkMsg.value = '';
  batchResults.value = [];
  dirForm.value.studentId = '';
  onDirStudentChange('');
  manualForm.value.personKey = '';
  manualForm.value.memo = '';
  manualMsg.value = '';
  dirForm.value.memo = '';
  studentList.value = [];
  if (!isTeacher.value) fetchStudents();
  fetchRecords();
  fetchPendingSessions();
  fetchMakeupSessions();
  fetchMyDiscrepanciesMap();
  if (!isTeacher.value) {
    fetchPending();
    if (activeTab.value === 'teacher') fetchTeacherRecords();
  }
});
</script>

<style scoped>

.att-records-disclosure .att-checkin-card {
  margin: 0;
  border: 0;
  box-shadow: none;
}

.att-empty {
  padding: 24px; text-align: center; font-size: 14px; color: var(--ds-ink-mute);
}
.att-required { color: var(--danger); }

/* Check-in card */
.att-checkin-card { padding: 20px 24px; }

/* Row selected highlight */
.att-row-selected { background: rgba(232,121,36,0.04); }
.att-row-selected td { background: transparent; }

/* Desktop / Mobile visibility */
.att-desktop-only { display: block; }
.att-mobile-only { display: none; }

/* Table */
.att-table-scroll { overflow-x: auto; }
.att-time-range { font-weight: 600; font-size: 13.5px; white-space: nowrap; }
.att-time-sep { color: var(--text-light); font-size: 13px; }
.att-person-name { font-weight: 600; font-size: 13.5px; }


/* Messages */
.att-msg {
  margin-top: 10px; padding: 8px 14px; border-radius: 8px; font-size: 13px; font-weight: 500;
}
.att-msg.success { background: var(--success-bg); color: var(--success); }
.att-msg.error { background: var(--danger-bg); color: var(--ds-danger-text); }

/* ──────── Responsive ──────── */
@media (max-width: 768px) {
  .att-desktop-only { display: none; }
  .att-mobile-only { display: flex; }

}

@media (max-width: 480px) {
  .att-checkin-card { padding: 16px; }
}

.att-missing-cta-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-left: auto;
  flex-wrap: wrap;
}
.att-field-err {
  font-size: 12px;
  color: var(--ds-danger);
  margin: 4px 0 0;
}
.att-spin {
  animation: att-spin-anim 0.8s linear infinite;
  font-size: 16px;
  vertical-align: middle;
}
@keyframes att-spin-anim { to { transform: rotate(360deg); } }

@media (max-width: 768px) {
  .att-missing-cta { flex-wrap: wrap; }
  .att-missing-cta-actions { width: 100%; justify-content: flex-end; }
}
@media (max-width: 480px) {
  .att-missing-cta-actions { flex-direction: column; align-items: stretch; }
  .att-missing-cta-actions > button { width: 100%; justify-content: center; }
}
</style>

<style>
.att-missing-cta {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 12px;
  padding: 10px 14px;
  border: 1px dashed var(--ds-hairline);
  border-radius: 8px;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  font-size: var(--tpl-text-body);
}
.att-missing-cta .material-symbols-outlined { font-size: 18px; color: var(--ds-warning); }
.att-missing-link {
  margin-left: auto;
  background: none;
  border: 0;
  color: var(--ds-primary-text);
  font-size: var(--tpl-text-body);
  font-weight: 600;
  cursor: pointer;
  padding: 6px 10px;
  min-height: 44px;
  text-decoration: underline;
}
.att-missing-link:hover { color: var(--ds-primary-text); }

/* Toast */
.sd-toast {
  position: fixed;
  top: 24px;
  right: 24px;
  z-index: 10060;
  background: var(--ds-success);
  color: var(--ds-canvas);
  padding: 12px 18px;
  border-radius: 8px;
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.2);
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
  max-width: calc(100vw - 48px);
}
.sd-toast-error { background: var(--ds-danger); }
.sd-toast-info { background: var(--ds-primary); }
.sd-toast .material-symbols-outlined { font-size: 20px; }
.sd-toast-enter-active,
.sd-toast-leave-active { transition: all 200ms ease; }
.sd-toast-enter-from { opacity: 0; transform: translateY(-8px); }
.sd-toast-leave-to { opacity: 0; transform: translateY(-8px); }

@media (max-width: 480px) {
  .sd-toast { top: 12px; right: 12px; left: 12px; }
}

/* Keep attendance actions and compact filters on the shared touch rhythm. */
.att-page button {
  min-height: var(--ds-control-height-touch, 44px);
}
.att-page input:not([type="checkbox"]),
.att-page select,
.att-page textarea {
  min-height: var(--ds-control-height-touch, 44px);
}
.att-page .at-btn {
  min-height: var(--ds-control-height-touch, 44px) !important;
}
</style>
