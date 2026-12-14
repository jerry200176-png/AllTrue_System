<template>
  <Tabs :model-value="pageMode" :class="['lr-page', 'at-page', 'tw:block', { 'lr-page--teacher': isTeacher }]" @update:model-value="setPageMode">
    <PageHeader
      :title="pageMode === 'parent_messages' ? (isTeacher ? '家長回覆' : '家長留言') : (isTeacher ? '評量待辦' : '學習評量表')"
      :context="pageMode === 'parent_messages' ? (isTeacher ? '先看新留言與尚未回覆；範圍為我的所有分校' : '查看範圍：目前分校（可改）') : (isTeacher ? '先處理未填與需修改；完整評量需要時再展開' : '先處理待審與需修改的評量；已核准僅供查閱')"
      data-guide="learning-header"
    >
      <template v-if="pageMode !== 'parent_messages'" #actions>
        <Button
          type="button"
          variant="outline"
          :class="control.pageIcon"
          aria-label="重新整理"
          title="重新整理"
          :disabled="recordsPagination.loading"
          :aria-busy="recordsPagination.loading || undefined"
          @click="fetchRecords"
        >
          <RefreshCw aria-hidden="true" :class="{ 'tw:motion-safe:animate-spin': recordsPagination.loading }" />
        </Button>
        <Button v-if="isTeacher" type="button" variant="outline" :class="control.page" @click="openDraftPanel">
          草稿<span v-if="draftList.length > 0" class="tw:tabular-nums">（{{ draftList.length }}）</span>
        </Button>
        <Button type="button" variant="outline" :class="control.page" @click="openExportModal">匯出評量圖</Button>
        <Button v-if="isTeacher" type="button" :class="control.page" @click="focusTeacherSchedule">從課表填寫</Button>
      </template>
    </PageHeader>
    <p v-if="targetRecordUnavailable" role="alert" class="lr-field-hint">
      無法開啟所選評量。請回教學工作台重新整理，再選一次。
    </p>

    <TabsList
      v-if="isTeacher || isDirectorRole"
      :aria-label="isTeacher ? '評量待辦與家長回覆' : '學習評量與家長留言'"
      :class="[pageTabs.list, 'tw:mb-3 tw:h-auto tw:w-full tw:justify-start tw:overflow-visible tw:rounded-none tw:bg-transparent tw:p-0']"
      @keydown.up.prevent="focusOtherLearningMode"
      @keydown.down.prevent="focusOtherLearningMode"
    >
      <TabsTrigger as-child value="records" :class="learningModeTab(pageMode === 'records')">
        <button id="lr-mode-records" type="button" aria-controls="lr-mode-panel">
          {{ isTeacher ? '評量待辦' : '學習評量' }}
        </button>
      </TabsTrigger>
      <TabsTrigger as-child value="parent_messages" :class="learningModeTab(pageMode === 'parent_messages')">
        <button id="lr-mode-parent-messages" type="button" aria-controls="lr-mode-panel">
          {{ isTeacher ? '家長回覆' : '家長留言' }}
        </button>
      </TabsTrigger>
    </TabsList>

    <div
      id="lr-mode-panel"
      :role="isTeacher || isDirectorRole ? 'tabpanel' : undefined"
      :aria-labelledby="isTeacher || isDirectorRole ? (pageMode === 'records' ? 'lr-mode-records' : 'lr-mode-parent-messages') : undefined"
    >

    <!-- Teacher quick-filter tabs -->
    <div v-if="isTeacher && pageMode === 'records'" class="lr-review-tabs" data-guide="learning-teacher-tabs">
      <div class="tw:flex tw:flex-wrap tw:gap-1.5" role="tablist" aria-label="老師評量審核狀態">
        <FilterChip
          id="lr-teacher-tab-all"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="teacherFilterTab === 'all'"
          :active="teacherFilterTab === 'all'"
          :toggle="false"
          :count="(records || []).length"
          @click="selectTeacherReviewTab('all')"
        >全部</FilterChip>
        <FilterChip
          id="lr-teacher-tab-pending"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="teacherFilterTab === 'pending'"
          :active="teacherFilterTab === 'pending'"
          :toggle="false"
          :count="kpiPendingOnlyCount || null"
          @click="selectTeacherReviewTab('pending')"
        >待審核</FilterChip>
        <FilterChip
          id="lr-teacher-tab-changes_requested"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="teacherFilterTab === 'changes_requested'"
          :active="teacherFilterTab === 'changes_requested'"
          :toggle="false"
          :count="changesRequestedCount || null"
          @click="selectTeacherReviewTab('changes_requested')"
        >需修改</FilterChip>
        <FilterChip
          id="lr-teacher-tab-approved"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="teacherFilterTab === 'approved'"
          :active="teacherFilterTab === 'approved'"
          :toggle="false"
          :count="approvedCount"
          @click="selectTeacherReviewTab('approved')"
        >已核准</FilterChip>
      </div>
    </div>

    <!-- Director review queue tabs -->
    <div v-if="isDirectorRole && pageMode === 'records'" class="lr-review-tabs" data-guide="learning-director-review-tabs">
      <div class="tw:flex tw:flex-wrap tw:gap-1.5" role="tablist" aria-label="主任評量審核佇列">
        <FilterChip
          id="lr-review-tab-pending"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="reviewTab === 'pending'"
          :active="reviewTab === 'pending'"
          :toggle="false"
          :count="serverPendingBadge || null"
          @click="reviewTab = 'pending'; exitSelectionMode()"
        >待主任核准</FilterChip>
        <FilterChip
          id="lr-review-tab-changes_requested"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="reviewTab === 'changes_requested'"
          :active="reviewTab === 'changes_requested'"
          :toggle="false"
          :count="serverChangesBadge || null"
          @click="reviewTab = 'changes_requested'; exitSelectionMode()"
        >老師需修改</FilterChip>
        <FilterChip
          id="lr-review-tab-approved"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="reviewTab === 'approved'"
          :active="reviewTab === 'approved'"
          :toggle="false"
          :count="serverApprovedBadge"
          @click="reviewTab = 'approved'; exitSelectionMode()"
        >已核准</FilterChip>
        <FilterChip
          id="lr-review-tab-rejected"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="reviewTab === 'rejected'"
          :active="reviewTab === 'rejected'"
          :toggle="false"
          @click="reviewTab = 'rejected'; exitSelectionMode()"
        >已退回</FilterChip>
        <FilterChip
          id="lr-review-tab-all"
          role="tab"
          aria-controls="lr-review-panel"
          :aria-selected="reviewTab === 'all'"
          :active="reviewTab === 'all'"
          :toggle="false"
          @click="reviewTab = 'all'; exitSelectionMode()"
        >全部</FilterChip>
      </div>

      <div class="lr-toolbar-row">
        <div
          v-if="reviewTab === 'pending' || reviewTab === 'changes_requested' || reviewTab === 'approved' || reviewTab === 'all'"
          class="lr-fill-segment tw:flex tw:flex-wrap tw:gap-1"
          role="group"
          aria-label="填寫狀態"
          title="未填：待審／需修改且正文未填；已填：只顯示評量正文已填寫的紀錄"
        >
          <FilterChip
            v-for="opt in fillLensOptions"
            :key="opt.value"
            :active="fillLens === opt.value"
            @click="fillLens = opt.value"
          >{{ opt.label }}</FilterChip>
        </div>

        <!-- Selection mode toggle: checkboxes/batch bar only appear once this is on
             (Gmail/Files-app pattern) instead of cluttering every row by default. -->
        <Button
          v-if="reviewTab === 'pending' || reviewTab === 'changes_requested'"
          type="button"
          variant="outline"
          class="tw:min-h-11 tw:text-tpl-caption"
          :aria-pressed="selectionMode"
          @click="toggleSelectionMode"
        >{{ selectionMode ? '取消選取' : '批次操作' }}</Button>
      </div>

      <div v-if="isDirectorRole" class="tw:mt-2 tw:flex tw:flex-wrap tw:gap-x-4 tw:gap-y-1 tw:text-tpl-caption tw:text-tpl-secondary" role="note">
        <strong class="tw:text-foreground">{{ directorReviewHint }}</strong>
        <span>評量內容：未填／已填</span>
        <span>審核：待主任核准／老師需修改／已核准／已退回</span>
      </div>

      <SelectionBar
        v-if="selectionMode"
        label="評量批次操作"
        class="tw:mt-3 tw:grid tw:grid-cols-1 tw:rounded-xl tw:border tw:border-border tw:md:flex"
      >
        <span class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-x-3">
          <label class="tw:inline-flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2 tw:text-tpl-caption tw:has-[:disabled]:cursor-not-allowed">
            <Checkbox
              :model-value="selectAllState"
              :disabled="selection.empty"
              class="tw:relative tw:size-5 tw:after:absolute tw:after:-inset-3 tw:after:content-['']"
              aria-label="全選本頁"
              @update:model-value="(value) => selection.toggleAll(value === true)"
            />
            全選本頁
          </label>
          <span class="tw:text-tpl-caption tw:font-normal tw:text-tpl-secondary tw:tabular-nums" role="status">
            {{ selection.count ? `已選 ${selection.count} 筆` : '未選取' }}
          </span>
        </span>
        <template #actions>
          <Button type="button" :class="[control.row, 'tw:max-md:flex-1']" :disabled="batchOperating || selection.count === 0" @click="batchApproveSelected">批次核准</Button>
          <Button type="button" variant="outline" :class="[control.row, 'tw:max-md:flex-1']" :disabled="batchOperating || selection.count === 0" @click="openRequestChanges">批次需修改</Button>
        </template>
      </SelectionBar>
    </div>

    <div v-if="isTeacher || isDirectorRole" class="lr-filters-bar" data-guide="learning-quick-filters">
      <div class="lr-filters-quick">
        <FilterChip
          v-if="targetStudentClassIds.length"
          class="lr-target-scope-chip tw:h-auto tw:max-w-full tw:whitespace-normal"
          active
          :toggle="false"
          data-testid="lr-target-student-scope"
          :aria-label="`取消只看${targetStudentLabel || '這位學生'}的課程`"
          @click="clearTargetStudentClasses()"
        >只看{{ targetStudentLabel || '這位學生' }}的課程 · 取消</FilterChip>
        <FilterChip
          v-if="historyStudent"
          class="lr-target-scope-chip tw:h-auto tw:max-w-full tw:whitespace-normal"
          active :toggle="false" data-testid="lr-history-student"
          @click="clearHistoryStudent(true)"
        >{{ historyStudent.name }}的上課紀錄 · 取消</FilterChip>
        <div v-if="pageMode === 'parent_messages'" class="lr-filter-group" role="group" aria-label="家長留言篩選">
          <FilterChip :active="feedbackFilter === 'awaiting_reply'" @click="feedbackFilter = 'awaiting_reply'">尚未回覆</FilterChip>
          <FilterChip :active="feedbackFilter === 'unread'" :count="unreadParentFeedbackCount || null" @click="feedbackFilter = 'unread'">新留言</FilterChip>
          <FilterChip :active="feedbackFilter === 'has'" @click="feedbackFilter = 'has'">全部留言</FilterChip>
        </div>
        <div v-else class="lr-filter-group" role="group" aria-label="評量快捷篩選">
          <FilterChip
            v-if="unfilledShortcutCount > 0"
            :active="isTeacher ? teacherPriorityFilter === 'unfilled' : onlyUnfilled"
            :count="unfilledShortcutCount"
            @click="toggleUnfilledShortcut()"
          >未填</FilterChip>
          <FilterChip
            v-if="unreadParentFeedbackCount > 0"
            :active="feedbackFilter === 'unread'"
            :count="unreadParentFeedbackCount"
            @click="feedbackFilter = feedbackFilter === 'unread' ? 'all' : 'unread'; showMoreFilters = true"
          >新留言</FilterChip>
          <Button
            type="button"
            variant="outline"
            :class="control.row"
            :aria-expanded="showMoreFilters"
            aria-controls="lr-secondary-filters"
            @click="showMoreFilters = !showMoreFilters"
          >
            {{ isTeacher ? '優先與留言' : '留言篩選' }}
            <span v-if="activeSecondaryFilterCount" class="tw:tabular-nums">{{ activeSecondaryFilterCount }} 項</span>
            <ChevronDown v-if="!showMoreFilters" aria-hidden="true" />
            <ChevronUp v-else aria-hidden="true" />
          </Button>
        </div>
      </div>

      <div v-show="pageMode === 'records' && showMoreFilters" id="lr-secondary-filters" class="lr-filters-panel">
        <div v-if="isTeacher" class="lr-filter-group" role="group" aria-labelledby="lr-priority-filter-label">
          <span id="lr-priority-filter-label" class="lr-feedback-filter-label">優先</span>
          <FilterChip :active="teacherPriorityFilter === 'all'" @click="selectTeacherPriority('all')">全部</FilterChip>
          <FilterChip :active="teacherPriorityFilter === 'unfilled'" @click="selectTeacherPriority('unfilled')">未填優先</FilterChip>
          <FilterChip :active="teacherPriorityFilter === 'changes_requested'" @click="selectTeacherPriority('changes_requested')">需修改</FilterChip>
          <FilterChip :active="teacherPriorityFilter === 'overdue'" @click="selectTeacherPriority('overdue')">逾期</FilterChip>
        </div>
        <div class="lr-filter-group" role="group" aria-labelledby="lr-feedback-filter-label">
          <span id="lr-feedback-filter-label" class="lr-feedback-filter-label">家長留言</span>
          <FilterChip :active="feedbackFilter === 'all'" @click="feedbackFilter = 'all'">全部</FilterChip>
          <FilterChip :active="feedbackFilter === 'has'" :count="parentFeedbackCount || null" @click="feedbackFilter = 'has'">有留言</FilterChip>
          <FilterChip :active="feedbackFilter === 'unread'" :count="unreadParentFeedbackCount || null" @click="feedbackFilter = 'unread'">新留言</FilterChip>
          <FilterChip :active="feedbackFilter === 'awaiting_reply'" @click="feedbackFilter = 'awaiting_reply'">尚未回覆</FilterChip>
        </div>
      </div>
    </div>

    <div v-if="!isTeacher && !isDirectorRole" class="card lr-teacher-entry" data-guide="learning-teacher-login-entry">
      <div class="lr-teacher-entry__text">
        <h3>老師填寫入口</h3>
        <p>評量與課程綁定，老師登入後可直接從課表點堂次填寫，不需手動輸入學生、老師與時段。</p>
      </div>
      <button type="button" class="primary" @click="switchToTeacherLogin">切換到老師登入</button>
    </div>

    <SectionCard
      v-if="isTeacher && pageMode === 'records' && feedbackFilter === 'all'"
      title="課表"
      tabindex="-1"
      data-guide="learning-teacher-schedule"
      class="tw:scroll-mt-4 tw:my-3"
    >
      <template #actions>
        <div role="group" aria-label="課表檢視" class="tw:flex tw:flex-wrap tw:gap-1">
          <FilterChip :active="scheduleView === 'today'" @click="scheduleView = 'today'">今日</FilterChip>
          <FilterChip :active="scheduleView === 'week'" @click="scheduleView = 'week'">本週</FilterChip>
        </div>
      </template>

      <div v-if="teacherScheduleError" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:px-4 tw:py-3">
        <p class="tw:text-tpl-caption tw:text-tpl-secondary" role="alert">課表載入失敗，請再試一次。</p>
        <Button type="button" variant="outline" class="tw:min-h-11" @click="focusTeacherSchedule(); fetchTeacherClasses()">重新載入</Button>
      </div>
      <p v-if="teacherScheduleLoading" class="tw:px-4 tw:py-6 tw:text-center tw:text-tpl-caption tw:text-tpl-secondary" role="status">正在載入課表…</p>
      <template v-else-if="teacherSchedule?.owner === ownerEpoch && scheduleView === 'today'">
        <p v-if="todayEvents.length === 0" class="ts-today tw:px-4 tw:py-6 tw:text-center tw:text-tpl-caption tw:text-tpl-secondary" role="status">今日無排課</p>
        <ul v-else role="list" aria-label="今日課程" class="tw:m-0 tw:list-none tw:p-0">
          <LearningScheduleLesson v-for="lesson in todayEvents" :key="lesson.key" :lesson="lesson" :action-label="scheduleActionLabel(lesson)" :open-error="scheduleOpenErrorKey === lesson.key" @open="openScheduleLesson(lesson, $event)" />
        </ul>
      </template>
      <template v-else-if="teacherSchedule?.owner === ownerEpoch">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-y tw:border-border tw:px-4 tw:py-2">
          <Button type="button" variant="outline" class="tw:size-11 tw:p-0" aria-label="上一週" @click="weekOffset--"><ChevronLeft aria-hidden="true" /></Button>
          <p class="ts-week-label tw:text-tpl-body tw:font-semibold tw:tabular-nums" aria-live="polite">{{ weekLabel }}</p>
          <Button type="button" variant="outline" class="tw:size-11 tw:p-0" aria-label="下一週" @click="weekOffset++"><ChevronRight aria-hidden="true" /></Button>
        </div>
        <p v-if="weekHasEvents && weekTotalMissingCount === 0" class="tw:px-4 tw:py-2 tw:text-tpl-caption tw:text-tpl-secondary" role="status">本週無待填評量</p>
        <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:xl:grid-cols-7 tw:xl:divide-x tw:divide-border">
          <section v-for="day in weekDays" :key="day.date" class="tw:min-w-0 tw:border-b tw:border-border" :aria-labelledby="`learning-schedule-${day.date}`">
            <h4 :id="`learning-schedule-${day.date}`" class="tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-2 tw:px-4 tw:pt-3 tw:pb-2 tw:text-tpl-body tw:font-semibold" :aria-current="day.isToday ? 'date' : undefined">
              {{ day.label }}
              <span class="tw:tabular-nums">{{ day.shortDate }}</span>
              <span v-if="day.isToday" class="tw:text-tpl-caption tw:text-tpl-secondary">今日</span>
              <span v-if="day.missingCount" class="tw:text-tpl-caption tw:text-tpl-secondary">{{ day.missingCount }} 未填</span>
            </h4>
            <p v-if="day.events.length === 0" class="tw:px-4 tw:pb-3 tw:text-tpl-caption tw:text-tpl-secondary">無排課</p>
            <ul v-else role="list" class="tw:m-0 tw:list-none tw:p-0">
              <LearningScheduleLesson
                v-for="lesson in day.events" :key="lesson.key" :lesson="lesson" :action-label="scheduleActionLabel(lesson)"
                :open-error="scheduleOpenErrorKey === lesson.key" compact @open="openScheduleLesson(lesson, $event)"
              />
            </ul>
          </section>
        </div>
      </template>
    </SectionCard>

    <!-- ===== 一鍵補登 Modal ===== -->
    <div v-if="showBulkModal" class="modal-overlay lr-modal-overlay">
      <div class="lr-modal" style="max-width: 600px;">
        <div class="lr-modal-header">
          <h3>一鍵補登</h3>
          <button type="button" class="ghost icon" @click="showBulkModal = false">✕</button>
        </div>
        <div class="lr-form">
          <p style="color:var(--ds-ink-mute); font-size:13px; margin-bottom:12px;">選擇課程後，系統會先核准歷史堂次評量，並依固定星期自動往未來推算剩餘未排課堂次。</p>

          <div class="lr-form-grid" style="grid-template-columns:1fr 1fr; gap:12px;">
            <div class="form-group">
              <label>學生</label>
              <SearchableSelect v-model="bulkForm.studentId" :options="bulkStudentOptions" placeholder="選擇學生..." />
            </div>
            <div class="form-group">
              <label>課程</label>
              <select v-model="bulkForm.courseId" @change="loadBulkCourseDates">
                <option value="">-- 選擇課程 --</option>
                <option v-for="c in bulkCourseOptions" :key="c.id" :value="c.id">
                  {{ c.subject }} {{ c.days_label }} {{ c.start_time }}
                </option>
              </select>
            </div>
          </div>

          <div v-if="bulkDatesLoading" style="padding:8px; color:var(--ds-hairline);">計算上課日期中…</div>

          <div v-if="bulkDateList.length > 0 && !bulkDatesLoading" style="margin-top:12px;">
            <div style="font-size:13px; font-weight:600; margin-bottom:8px;">
              應上課日期（今日前共 {{ bulkDateList.length }} 堂，已勾選 {{ bulkSelectedDates.length }} 堂）
              <button type="button" class="ghost" style="margin-left:8px; padding:2px 10px; font-size:12px;" @click="toggleSelectAllDates">
                {{ bulkSelectedDates.length === bulkDateList.length ? '取消全選' : '全選' }}
              </button>
            </div>
            <div class="bulk-date-grid">
              <label v-for="d in bulkDateList" :key="d" :class="['bulk-date-item', { selected: bulkSelectedDates.includes(d), existing: bulkExistingDates.includes(d) }]">
                <input type="checkbox" :value="d" v-model="bulkSelectedDates" style="position:absolute;opacity:0;width:0;" />
                <span>{{ d }}</span>
                <span v-if="bulkExistingDates.includes(d)" style="font-size:10px; color:var(--ds-success);">✓已有</span>
              </label>
            </div>
          </div>

          <div class="lr-form-actions" style="margin-top:16px;">
            <button type="button" class="ghost" @click="showBulkModal = false">取消</button>
            <button type="button" class="primary" :disabled="bulkSelectedDates.length === 0 || bulkSubmitting" @click="submitBulkBackfill">
              {{ bulkSubmitting ? '補登中…' : `確認補登 ${bulkSelectedDates.length} 堂` }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <SectionCard data-guide="learning-filters" class="tw:my-3">
      <CollapsibleGroup
        :expanded="showAdvancedFilters"
        controls="lr-advanced-filters"
        toggle-id="lr-advanced-filters-toggle"
        toggle-class="tw:min-h-14"
        @toggle="showAdvancedFilters = !showAdvancedFilters"
      >
        <template #title>
          篩選條件
          <span v-if="activeFilterCount > 0" class="tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">（{{ activeFilterCount }}）</span>
        </template>
        <template v-if="hasActiveFilters" #actions>
          <Button type="button" variant="ghost" :class="control.row" @click="clearAdvancedFilters">清除全部</Button>
        </template>

        <div v-show="showAdvancedFilters" id="lr-advanced-filters">
          <form class="tw:grid tw:gap-4 tw:border-t tw:px-4 tw:py-4" novalidate @submit.prevent="!loadingAll && !dateRangeError && applyRecordFilters()">
            <div class="tw:grid tw:gap-3 tw:md:grid-cols-3">
              <div class="tw:grid tw:min-w-0 tw:gap-1">
                <label for="lr-student-name-filter" class="tw:text-tpl-caption tw:text-tpl-secondary">搜尋學生</label>
                <Input id="lr-student-name-filter" v-model="filters.student_name" type="search" autocomplete="off" placeholder="搜尋學生姓名…" :class="filterField" />
              </div>
              <div v-if="!isTeacher" class="tw:grid tw:min-w-0 tw:gap-1">
                <label for="lr-teacher-name-filter" class="tw:text-tpl-caption tw:text-tpl-secondary">搜尋老師</label>
                <Input id="lr-teacher-name-filter" v-model="filters.teacher_name" type="search" list="lr-teacher-name-options" autocomplete="off" placeholder="輸入老師姓名..." :class="filterField" />
                <datalist id="lr-teacher-name-options">
                  <option v-for="name in teacherFilterNames" :key="name" :value="name" />
                </datalist>
              </div>
              <div class="tw:grid tw:min-w-0 tw:gap-1">
                <label for="lr-subject-filter" class="tw:text-tpl-caption tw:text-tpl-secondary">科目</label>
                <select
                  id="lr-subject-filter"
                  v-model="filters.subject"
                  :class="filterField"
                  class="tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:py-0 tw:leading-normal tw:text-foreground tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
                  :disabled="availableSubjects.length === 0"
                  :title="availableSubjects.length === 0 ? '目前無科目資料' : '篩選範圍：目前已載入的記錄'"
                >
                  <option value="">全部科目</option>
                  <option v-for="subject in availableSubjects" :key="subject" :value="subject">{{ subject }}</option>
                </select>
              </div>
            </div>
            <fieldset class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0">
              <legend class="tw:mb-2 tw:p-0 tw:text-tpl-caption tw:font-semibold">日期範圍</legend>
              <div class="tw:grid tw:items-end tw:gap-3 tw:sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
                <div class="tw:grid tw:min-w-0 tw:gap-1">
                  <label for="lr-filter-start" class="tw:text-tpl-caption tw:text-tpl-secondary">起始日期</label>
                  <input id="lr-filter-start" type="date" v-model="filters.start_date" :class="[filterField, filterDateField]" @change="onDateRangeChange" />
                </div>
                <div class="tw:grid tw:min-w-0 tw:gap-1">
                  <label for="lr-filter-end" class="tw:text-tpl-caption tw:text-tpl-secondary">結束日期</label>
                  <input id="lr-filter-end" type="date" v-model="filters.end_date" :class="[filterField, filterDateField]" @change="onDateRangeChange" />
                </div>
                <div class="tw:sm:min-w-28">
                  <Button v-if="filters.start_date || filters.end_date" type="button" variant="outline" :class="control.row" @click="clearFilterDates">
                    清除日期
                  </Button>
                </div>
              </div>
              <Alert v-if="dateRangeError" tone="danger" class="tw:mt-2"><p class="tw:text-tpl-caption">{{ dateRangeError }}</p></Alert>
            </fieldset>
            <div>
              <Button type="submit" :class="control.row" :disabled="loadingAll || Boolean(dateRangeError)">
                <Search aria-hidden="true" />搜尋
              </Button>
            </div>
          </form>
        </div>
      </CollapsibleGroup>
    </SectionCard>

    <!-- Default time-window banner (Jira / Salesforce "Last N days" pattern).
         Shown whenever the page auto-applies the 90-day window. Offers a text-link
         escape ("查看全部歷史") that lifts the restriction for this session. -->
    <div v-if="isUsingDefaultWindow" class="lr-window-banner" role="status">
      <svg class="lr-window-banner__icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="12" cy="12" r="9"></circle>
        <polyline points="12 7 12 12 15 14"></polyline>
      </svg>
      <div class="lr-window-banner__text">
        <span>目前顯示 <strong>近 {{ defaultWindowDays }} 天</strong> 的評量記錄</span>
        <span class="lr-window-banner__sep">·</span>
        <span class="lr-window-banner__hint">較早記錄已暫時隱藏以加快載入</span>
      </div>
      <button
        type="button"
        class="lr-window-banner__cta"
        :disabled="recordsPagination.loading || loadingAll"
        @click="clearDefaultWindow"
      >查看全部歷史 →</button>
    </div>

    <!-- Hidden-by-tab info banner (GitHub Issues / Notion filter banner pattern) -->
    <div v-if="hiddenByTabCount > 0" class="lr-tab-filter-banner" role="status">
      <svg class="lr-tab-filter-banner__icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="12" cy="12" r="10"></circle>
        <line x1="12" y1="16" x2="12" y2="12"></line>
        <line x1="12" y1="8" x2="12.01" y2="8"></line>
      </svg>
      <div class="lr-tab-filter-banner__text">
        <span>目前僅顯示 <strong>{{ currentTabLabel }}</strong> 狀態</span>
        <span class="lr-tab-filter-banner__sep">·</span>
        <span>另有 <strong>{{ hiddenByTabCount }}</strong> 筆其他狀態被隱藏</span>
      </div>
      <button
        type="button"
        class="lr-tab-filter-banner__cta"
        @click="showAllStatuses"
      >顯示全部狀態 →</button>
    </div>

    <!-- ===== Records Grouped By Student ===== -->
      <div class="lr-view-toolbar" aria-label="評量顯示模式">
        <div v-if="!isNarrowViewport || !isTeacher" class="lr-view-toolbar__label">顯示模式</div>
        <div v-if="!isNarrowViewport || !isTeacher" class="lr-view-toggle" role="group" :aria-label="availableViewModes.length > 1 ? '切換列表或卡片' : '卡片檢視'">
        <button
          v-if="availableViewModes.includes('table')"
          type="button"
          :class="['lr-view-btn', { active: effectiveViewMode === 'table' }]"
          :aria-pressed="effectiveViewMode === 'table' ? 'true' : 'false'"
          @click="viewMode = 'table'"
        >
          <span class="material-symbols-outlined" aria-hidden="true">view_list</span>
          列表
        </button>
        <button
          type="button"
          :class="['lr-view-btn', { active: effectiveViewMode === 'card' }]"
          :aria-pressed="effectiveViewMode === 'card' ? 'true' : 'false'"
          @click="viewMode = 'card'"
        >
          <span class="material-symbols-outlined" aria-hidden="true">grid_view</span>
          卡片
        </button>
        </div>
        <Button
          type="button"
          variant="outline"
          :class="[control.row, 'lr-preview-toggle']"
          :aria-pressed="showContentPreview ? 'true' : 'false'"
          @click="showContentPreview = !showContentPreview"
        >
          <Eye aria-hidden="true" />
          {{ showContentPreview ? '收合完整評量' : '顯示完整評量' }}
        </Button>
      </div>

    <div
      class="card lr-table-card"
      data-guide="learning-table"
      :id="pageMode === 'records' ? 'lr-review-panel' : undefined"
      :role="pageMode === 'records' ? 'tabpanel' : undefined"
      :tabindex="pageMode === 'records' ? 0 : undefined"
      :aria-labelledby="pageMode === 'records' ? (isDirectorRole ? `lr-review-tab-${reviewTab}` : `lr-teacher-tab-${teacherFilterTab}`) : undefined"
    >
      <Alert v-if="recordsLoadError && records.length" tone="warning" class="tw:mb-3" data-testid="lr-incomplete-records"
        :title="teacherChangesRefreshing.size ? '更換已儲存，評量清單尚未更新' : '上課紀錄尚未載入完整'">
        <Button type="button" variant="outline" :class="control.row" @click="fetchRecords">重新載入評量清單</Button>
      </Alert>
      <div v-if="(recordsPagination.loading || !recordsSettled) && records.length === 0 && !recordsLoadError" class="lr-record-skeleton-grid" aria-hidden="true">
        <div v-for="i in 5" :key="i" class="lr-record-skeleton-card">
          <div class="lr-skel-line lr-skel-title"></div>
          <div class="lr-skel-line"></div>
          <div class="lr-skel-line short"></div>
        </div>
      </div>

      <div v-else-if="recordsLoadError && records.length === 0" class="lr-error-state" role="alert">
        <span class="material-symbols-outlined" aria-hidden="true">error</span>
        <strong>評量資料載入失敗</strong>
        <p>{{ recordsLoadError }}</p>
        <button type="button" class="primary" @click="fetchRecords">重新載入</button>
      </div>

      <div v-else-if="filteredGroupedRecords.length === 0" class="lr-empty-state enterprise-empty">
        <div class="lr-empty-icon" aria-hidden="true">
          <svg viewBox="0 0 64 64" width="64" height="64" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="28" cy="28" r="16"></circle>
            <line x1="41" y1="41" x2="54" y2="54"></line>
            <line x1="22" y1="28" x2="34" y2="28"></line>
          </svg>
        </div>
        <div class="lr-empty-title">
          <template v-if="isTeacher && teacherPriorityFilter === 'unfilled' && weekTotalMissingCount > 0">
            本週還有 {{ weekTotalMissingCount }} 堂尚未建立評量草稿
          </template>
          <template v-else-if="hasActiveFilters">找不到符合條件的評量記錄</template>
          <template v-else-if="isUsingDefaultWindow">近 {{ defaultWindowDays }} 天無評量記錄</template>
          <template v-else-if="isDirectorRole && reviewTab === 'pending'">目前沒有待主任核准的評量</template>
          <template v-else>尚無評量資料</template>
        </div>
        <div
          v-if="isTeacher && teacherPriorityFilter === 'unfilled' && weekTotalMissingCount > 0"
          class="lr-empty-desc"
        >
          這些堂次因為還沒填寫過評量，所以列表上看不到記錄。
          <br>
          請從「<strong>今日待辦</strong>」或「<strong>行事曆</strong>」直接點該堂次填寫，系統會自動建立評量草稿。
        </div>
        <div v-else-if="hasActiveFilters" class="lr-empty-desc">試著調整日期範圍、科目或清除篩選條件</div>
        <div v-else-if="isUsingDefaultWindow" class="lr-empty-desc">若要查看更早的記錄，請點擊下方按鈕。</div>
        <button v-if="hasActiveFilters" type="button" class="primary lr-empty-cta" @click="clearAllFilters">清除篩選條件</button>
        <button v-else-if="isUsingDefaultWindow" type="button" class="primary lr-empty-cta" @click="clearDefaultWindow">查看全部歷史</button>
      </div>

      <div v-else-if="effectiveViewMode === 'card'" class="lr-card-view">
        <section
          v-for="group in filteredGroupedRecords"
          :key="group.key"
          class="lr-card-student-group"
        >
          <div class="lr-card-student-head">
            <Button
              type="button"
              variant="ghost"
              :class="[control.row, 'lr-card-student-filter tw:h-auto tw:min-h-11 tw:justify-start tw:whitespace-normal']"
              :disabled="!group.student_id"
              :title="`只看 ${group.student_name} 的上課紀錄`"
              @click.stop.prevent="filterByStudent(group)"
            ><span class="lr-card-student-name">{{ group.student_name }}</span></Button>
            <span class="lr-group-count">{{ group.records.length }} 筆</span>
          </div>
          <div class="lr-card-grid">
            <article
              v-for="record in group.records"
              :key="record.id"
              class="lr-record-card"
              :class="{
                'has-feedback': record.parent_feedback,
                'is-unread': parentFeedbackUnread(record),
                'has-feedback-read': record.parent_feedback && !parentFeedbackUnread(record),
                'is-selected': selectionMode && selection.has(record.id)
              }"
              @click="handleRecordCardClick(record)"
            >
              <div class="lr-record-card__top">
                <div class="lr-record-card__title-row">
                  <label
                    v-if="selectionMode && isDirectorRole && (reviewTab === 'pending' || reviewTab === 'changes_requested') && (record.Status === 'pending' || record.Status === 'changes_requested')"
                    class="lr-record-card__selection"
                    @click.stop
                  >
                    <input
                      type="checkbox"
                      class="lr-record-card__select"
                      :checked="selection.has(record.id)"
                      @change="selection.toggle(record.id)"
                      :aria-label="'選取' + (record.student_name || '未命名學生') + ' ' + record.SessionDate + (record.StartTime ? ' ' + record.StartTime : '') + ' ' + (record.Subject || record.student_class_label || '未分類') + ' 的評量'"
                      title="選取以批次核准"
                    >
                  </label>
                  <div class="lr-record-card__identity">
                    <div class="lr-record-card__student">{{ record.student_name }}</div>
                    <div class="lr-record-card__meta">
                      {{ record.student_class_label || record.Subject || '未分類' }}
                      <span v-if="record.StudentClassID" class="lr-contract-id">#{{ record.StudentClassID }}</span>
                    </div>
                  </div>
                </div>
                <span :class="statusTagClass(record.Status)" class="status-tag">{{ cardReviewStatusLabel(record.Status) }}</span>
              </div>
              <div class="lr-record-card__time">
                <span class="material-symbols-outlined" aria-hidden="true">event</span>
                {{ record.SessionDate }} {{ record.StartTime || '' }}
                <span v-if="record.session_number"> · 第{{ record.session_number }}堂</span>
              </div>
              <div class="lr-record-card__chips">
                <button
                  v-if="record.parent_feedback"
                  type="button"
                  :class="['lr-parent-feedback-chip', parentFeedbackUnread(record) ? 'unread' : 'read']"
                  :aria-expanded="feedbackPreviewOpen.has(record.id) ? 'true' : 'false'"
                  :aria-label="feedbackPreviewOpen.has(record.id) ? '收合家長留言預覽' : (parentFeedbackUnread(record) ? '預覽新家長留言' : '預覽家長留言')"
                  @click.stop="toggleFeedbackPreview(record)"
                  :title="parentFeedbackUnread(record) ? '有新家長留言（點擊預覽）' : '家長留言（點擊預覽）'"
                >
                  💬 {{ parentFeedbackUnread(record) ? '新留言' : (record.parent_feedback?.awaiting_staff_reply ? '尚未回覆' : '家長留言') }}
                </button>
                <span
                  v-if="record.teacher_comment"
                  :class="['lr-teacher-comment-chip', teacherCommentUnread(record) ? 'unread' : 'read']"
                  :title="record.teacher_comment.content?.slice(0, 60)"
                >
                  📝 {{ teacherCommentUnread(record) ? '新主任評語' : '主任評語' }}
                </span>
                <span v-if="cardFillLabel(record)" :class="['fill-badge', fillLabelClass(record)]">{{ cardFillLabel(record) }}</span>
                <span v-if="!isTeacher" class="lr-record-card__teacher">{{ record.teacher_name || '未指派' }}</span>
              </div>
              <FeedbackInlinePreview
                v-if="record.parent_feedback"
                :record="record"
                :open="feedbackPreviewOpen.has(record.id)"
                @reply="openRecordAction"
              />
              <LearningRecordPreview v-if="showContentPreview" :record="record" />
              <div class="lr-record-card__actions" @click.stop>
                <Button type="button" variant="outline" :class="control.row" @click="openRecordAction(record, $event.currentTarget)">{{ primaryActionLabel(record) }}</Button>
                <Button v-if="isDirectorRole && record.id" type="button" variant="ghost" :class="[control.row, 'lr-btn-director-note']" @click="openDirectorNoteModal(record, $event)">主任評語</Button>
                <Button
                  v-if="canChangeTeacher(record)" type="button" variant="ghost" :class="control.row"
                  class="tw:aria-disabled:opacity-50" :aria-disabled="isTeacherChangeRefreshing(record) || undefined"
                  @click="openChangeTeacherModal(record, $event)"
                >換老師</Button>
                <Button v-if="canApprove(record)" type="button" :class="control.row" :disabled="isRollingBack(record)" @click="approveRecord(record)">核准</Button>
                <Button v-if="canRequestChanges(record)" type="button" variant="ghost" :class="control.row" :disabled="isRollingBack(record)" @click="openRequestChanges($event, record)">需修改</Button>
                <Button v-if="canRollbackApproval(record)" type="button" variant="outline" :class="control.row" :disabled="isRollingBack(record) || submitInFlight" @click="rollbackApproval(record)">{{ isRollbackPending(record) ? '處理中…' : '退回待審' }}</Button>
                <p v-if="rollbackIssue(record)" class="lr-record-card__action-status" role="status">
                  {{ rollbackIssue(record) }}
                  <Button type="button" variant="outline" :class="control.row" :disabled="isRollbackPending(record)" @click="recheckRollback(record)">重新查詢狀態</Button>
                </p>
              </div>
            </article>
          </div>
        </section>
      </div>

      <div v-else class="lr-groups">
        <AtDisclosureCard
          v-for="(group) in filteredGroupedRecords"
          :key="group.key"
          class="lr-group"
          :stacked="group.records.length > 1"
          :open="openGroupKeys.has(group.key)"
          @update:open="setGroupOpen(group.key, $event)"
        >
          <template #actions>
            <button
              type="button"
              class="lr-group-student lr-group-student-btn"
              :disabled="!group.student_id"
              :title="`只看 ${group.student_name} 的上課紀錄`"
              @click="filterByStudent(group)"
            >{{ group.student_name }}</button>
          </template>
          <template #summary>
            <span class="lr-group-title">
              <span class="lr-group-count">{{ group.records.length }} 筆</span>
              <span v-if="group.pending_count > 0" class="lr-group-pending">{{ group.pending_count }} 待處理</span>
              <span v-if="group.unfilled_body_count > 0" class="lr-group-unfilled">{{ group.unfilled_body_count }} 未填</span>
              <span v-if="group.oldest_date" class="lr-group-date-range" :title="'本學生已載入評量日期範圍'">
                <span class="lr-group-date-range-label">日期</span>
                <span v-if="group.oldest_date === group.newest_date">{{ group.oldest_date }}</span>
                <span v-else>{{ group.oldest_date }} ～ {{ group.newest_date }}</span>
              </span>
            </span>
            <span class="lr-group-hint">展開 / 收合</span>
          </template>

          <div class="lr-subject-subgroups">
            <div
              v-for="sg in group.subjectGroups"
              :key="sg.subject"
              class="lr-subject-subgroup"
              :class="{ 'lr-subject-uncategorized': sg.subject === '未分類' }"
            >
              <div class="lr-subject-header">
                <span class="lr-subject-name">{{ sg.subject }}</span>
                <span class="lr-subject-count" :title="`目前顯示 ${sg.count} 筆`">{{ sg.count }}</span>
                <div v-if="sg.statusCounts" class="lr-status-chips" aria-label="本科目狀態分佈">
                  <span
                    v-if="sg.statusCounts.approved"
                    class="lr-status-chip chip-approved"
                    :class="{ 'chip-muted': !isStatusInCurrentTab('approved') }"
                  >
                    <span class="lr-chip-dot"></span>已核准 {{ sg.statusCounts.approved }}
                  </span>
                  <span
                    v-if="sg.statusCounts.pending"
                    class="lr-status-chip chip-pending"
                    :class="{ 'chip-muted': !isStatusInCurrentTab('pending') }"
                  >
                    <span class="lr-chip-dot"></span>待審 {{ sg.statusCounts.pending }}
                  </span>
                  <span
                    v-if="sg.statusCounts.changes_requested"
                    class="lr-status-chip chip-changes"
                    :class="{ 'chip-muted': !isStatusInCurrentTab('changes_requested') }"
                  >
                    <span class="lr-chip-dot"></span>需修改 {{ sg.statusCounts.changes_requested }}
                  </span>
                  <span
                    v-if="sg.statusCounts.rejected"
                    class="lr-status-chip chip-rejected"
                    :class="{ 'chip-muted': !isStatusInCurrentTab('rejected') }"
                  >
                    <span class="lr-chip-dot"></span>退回 {{ sg.statusCounts.rejected }}
                  </span>
                </div>
                <button
                  v-if="sg.hiddenCount > 0"
                  type="button"
                  class="lr-subject-show-all"
                  :title="`切換至「全部」tab 以顯示本科目另外 ${sg.hiddenCount} 筆`"
                  @click.stop="showAllStatuses"
                >
                  另有 {{ sg.hiddenCount }} 筆未顯示 →
                </button>
              </div>
              <div class="lr-table-scroll">
                <table>
                  <thead>
                    <tr>
                      <th v-if="selectionMode && isDirectorRole && (reviewTab === 'pending' || reviewTab === 'changes_requested')" style="width:36px">
                        <Checkbox
                          :model-value="selectAllState"
                          :disabled="selection.empty"
                          class="tw:size-5"
                          aria-label="全選本頁評量"
                          @update:model-value="(value) => selection.toggleAll(value === true)"
                        />
                      </th>
                      <th>日期</th>
                      <th>學生 / 班級</th>
                      <th>科目</th>
                      <th v-if="!isTeacher">授課老師</th>
                      <th>填寫</th>
                      <th>狀態</th>
                      <th style="text-align:right">操作</th>
                    </tr>
                  </thead>
                  <tbody>
                    <template v-for="record in sg.records" :key="record.id">
                    <tr class="lr-table-row" :class="{ 'lr-row-unfilled': fillLabelClass(record) === 'fill-missing', 'lr-row-has-feedback': record.parent_feedback && !parentFeedbackUnread(record), 'lr-row-unread': parentFeedbackUnread(record), 'lr-row-urgent': isUrgentTeacherRecord(record), 'is-selected': selectionMode && selection.has(record.id) }" @click="handleRecordCardClick(record)">
                      <td v-if="selectionMode && isDirectorRole && (reviewTab === 'pending' || reviewTab === 'changes_requested')" @click.stop>
                        <input
                          v-if="record.Status === 'pending' || record.Status === 'changes_requested'"
                          type="checkbox"
                          :checked="selection.has(record.id)"
                          @change="selection.toggle(record.id)"
                          :aria-label="'選取' + (record.student_name || '未命名學生') + ' ' + record.SessionDate + (record.StartTime ? ' ' + record.StartTime : '') + ' ' + (record.Subject || record.student_class_label || '未分類') + ' 的評量'"
                        >
                      </td>
                      <td>
                        <span class="lr-date">{{ record.SessionDate }}</span>
                        <span class="lr-time">{{ record.StartTime }}</span>
                        <span v-if="record.session_number" class="lr-session-num">第{{ record.session_number }}堂</span>
                      </td>
                      <td>
                        <div class="lr-student-name">{{ record.student_name }}</div>
                        <div class="lr-class-label">
                          {{ record.student_class_label || record.Subject }}
                          <span v-if="record.StudentClassID" class="lr-contract-id">#{{ record.StudentClassID }}</span>
                        </div>
                        <button
                          v-if="record.parent_feedback"
                          type="button"
                          :class="['lr-parent-feedback-chip', parentFeedbackUnread(record) ? 'unread' : 'read']"
                          :aria-expanded="feedbackPreviewOpen.has(record.id) ? 'true' : 'false'"
                          :aria-label="feedbackPreviewOpen.has(record.id) ? '收合家長留言預覽' : (parentFeedbackUnread(record) ? '預覽新家長留言' : '預覽家長留言')"
                          @click.stop="toggleFeedbackPreview(record)"
                          :title="record.parent_feedback.content?.slice(0,60)"
                        >💬 {{ parentFeedbackUnread(record) ? '新留言' : (record.parent_feedback?.awaiting_staff_reply ? '尚未回覆' : '家長留言') }}</button>
                        <span
                          v-if="record.teacher_comment"
                          :class="['lr-teacher-comment-chip', teacherCommentUnread(record) ? 'unread' : 'read']"
                          :title="record.teacher_comment.content?.slice(0,60)"
                        >📝 {{ teacherCommentUnread(record) ? '新主任評語' : '主任評語' }}</span>
                        <FeedbackInlinePreview
                          v-if="record.parent_feedback"
                          :record="record"
                          :open="feedbackPreviewOpen.has(record.id)"
                          @reply="openRecordAction"
                        />
                      </td>
                      <td>
                        <span class="tag">{{ record.student_class_label || record.Subject }}</span>
                      </td>
                      <td v-if="!isTeacher">{{ record.teacher_name }}</td>
                      <td>
                        <span v-if="cardFillLabel(record)" :class="['fill-badge', fillLabelClass(record)]">{{ cardFillLabel(record) }}</span>
                        <span v-else class="fill-badge-na">—</span>
                      </td>
                      <td>
                        <span :class="statusTagClass(record.Status)" class="status-tag">
                          {{ cardReviewStatusLabel(record.Status) }}
                        </span>
                      </td>
                      <td class="lr-actions" @click.stop>
                        <div class="lr-actions-inner">
                          <button type="button" class="ghost xs" @click="openRecordAction(record, $event.currentTarget)">{{ primaryActionLabel(record) }}</button>
                          <button v-if="isDirectorRole && record.id" type="button" class="ghost xs lr-btn-director-note" @click="openDirectorNoteModal(record, $event)">主任評語</button>
                          <button
                            v-if="canChangeTeacher(record)" type="button" class="ghost xs tw:aria-disabled:opacity-50"
                            :aria-disabled="isTeacherChangeRefreshing(record) || undefined"
                            @click="openChangeTeacherModal(record, $event)"
                          >換老師</button>
                          <span v-if="showTimeLockHint(record)" class="lr-lock-hint">未開放</span>
                          <button v-if="canApprove(record)" type="button" class="primary xs" :disabled="isRollingBack(record)" @click="approveRecord(record)">核准</button>
                          <button v-if="canRequestChanges(record)" type="button" class="ghost xs" :disabled="isRollingBack(record)" @click="openRequestChanges($event, record)">需修改</button>
                          <button v-if="canRollbackApproval(record)" type="button" class="ghost xs" :disabled="isRollingBack(record) || submitInFlight" @click="rollbackApproval(record)">{{ isRollbackPending(record) ? '處理中…' : '退回待審' }}</button>
                          <span v-if="rollbackIssue(record)" role="status">{{ rollbackIssue(record) }} <button type="button" class="ghost xs" :disabled="isRollbackPending(record)" @click="recheckRollback(record)">重新查詢狀態</button></span>
                          <button v-if="canDelete(record)" type="button" class="danger xs" @click="deleteRecord(record)">刪除</button>
                        </div>
                      </td>
                    </tr>
                    <tr v-if="showContentPreview" :key="`${record.id}-preview`" class="lr-preview-row">
                      <td :colspan="previewColspan">
                        <LearningRecordPreview :record="record" />
                      </td>
                    </tr>
                    </template>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </AtDisclosureCard>
      </div>

      <!-- Load More / Load All (slide-up fade once fully loaded). -->
      <transition name="lr-loadmore-slide">
        <div v-if="!recordsLoadError && (records.length < recordsPagination.total || loadingAll)" class="lr-load-more">
          <div class="lr-load-more-actions">
            <button
              type="button"
              class="lr-load-more-btn"
              :disabled="recordsPagination.loading || loadingAll"
              :title="loadingAll ? '正在載入全部記錄，請稍候' : ''"
              @click="loadMoreRecords"
            >
              <span class="lr-load-more-title">
                {{ recordsPagination.loading && !loadingAll ? '載入中…' : '載入下一頁' }}
              </span>
              <span v-if="!(recordsPagination.loading && !loadingAll)" class="lr-load-more-sub">
                +{{ Math.min(Math.max(recordsPagination.total - records.length, 0), 200) }} 筆
              </span>
            </button>
            <button
              type="button"
              class="lr-load-all-btn"
              :disabled="recordsPagination.loading && !loadingAll"
              :title="loadingAll ? '正在載入全部記錄，請稍候' : `一次載入全部 ${recordsPagination.total} 筆`"
              @click="loadAllRecords"
            >
              <span class="lr-load-all-title">
                {{ loadingAll ? `載入中… (${records.length} / ${recordsPagination.total})` : '載入全部記錄' }}
              </span>
              <span v-if="!loadingAll" class="lr-load-more-sub">
                全部 {{ recordsPagination.total }} 筆
              </span>
            </button>
          </div>
          <div class="lr-load-more-hint">
            已顯示 <strong>{{ records.length }}</strong> / {{ recordsPagination.total }} 筆<span v-if="loadedOldestDate"> · 最早 <strong>{{ loadedOldestDate }}</strong></span>
          </div>
          <div v-if="recordsPagination.loading || loadingAll" class="lr-skeleton-rows" aria-hidden="true">
            <div v-for="i in 3" :key="i" class="lr-skeleton-row"></div>
          </div>
        </div>
      </transition>
    </div>

    </div>

    <Dialog :open="showChangeTeacherModal" @update:open="requestTeacherChangeClose">
      <DialogContent
        :show-close-button="false"
        class="tw:max-h-[calc(100dvh-env(safe-area-inset-top)-env(safe-area-inset-bottom)-2rem)] tw:overflow-y-auto tw:p-4 tw:sm:max-w-lg"
        @close-auto-focus="focusTeacherChangeTrigger"
      >
        <DialogHeader class="tw:grid tw:grid-cols-[minmax(0,1fr)_auto] tw:items-start tw:gap-3 tw:text-left">
          <div>
            <DialogTitle class="tw:text-tpl-unit">更換授課老師</DialogTitle>
            <DialogDescription class="tw:mt-2 tw:text-tpl-caption tw:text-tpl-secondary">
              預設只更換這一堂的老師。
            </DialogDescription>
          </div>
          <DialogClose as-child>
            <Button type="button" variant="ghost" class="tw:size-11 tw:p-0" aria-label="關閉更換授課老師" :disabled="teacherChangeSubmitting">
              <X aria-hidden="true" />
            </Button>
          </DialogClose>
        </DialogHeader>
        <form class="tw:grid tw:min-w-0 tw:gap-4" @submit.prevent="submitTeacherChange">
          <dl class="lr-teacher-change-details">
            <div><dt>學生</dt><dd>{{ teacherChangeForm.student_name }}</dd></div>
            <div><dt>上課日期</dt><dd>{{ teacherChangeForm.session_date }}</dd></div>
            <div><dt>目前老師</dt><dd>{{ teacherChangeForm.current_teacher_name }}</dd></div>
          </dl>
          <div class="tw:grid tw:min-w-0 tw:gap-1">
            <label for="lr-new-teacher" class="tw:text-tpl-body tw:font-semibold">新老師</label>
            <SearchableSelect
              v-model="teacherChangeForm.teacher_id"
              input-id="lr-new-teacher"
              :options="teacherOptions"
              :disabled="teacherChangeSubmitting || teacherListStatus !== 'ready'"
              class="lr-teacher-change-picker"
              placeholder="搜尋並選擇老師…"
            />
            <p v-if="teacherListStatus === 'loading'" role="status" class="tw:text-tpl-caption">載入老師清單中…</p>
            <Alert v-else-if="teacherListStatus === 'error'" tone="danger">
              <p class="tw:text-tpl-body">老師清單載入失敗。</p>
              <Button type="button" variant="outline" class="tw:mt-2" :class="control.row" @click="fetchTeachers">
                重新載入老師清單
              </Button>
            </Alert>
            <p v-else-if="!teacherOptions.length" role="status" class="tw:text-tpl-caption">目前分校沒有可選的授課老師。</p>
          </div>
          <div class="tw:grid tw:min-w-0 tw:gap-1">
            <label for="lr-teacher-change-reason" class="tw:text-tpl-body tw:font-semibold">調整原因</label>
            <Textarea
              id="lr-teacher-change-reason"
              v-model="teacherChangeForm.reason"
              class="tw:text-tpl-body tw:md:text-tpl-body"
              rows="3"
              maxlength="255"
              placeholder="例如轉由陳老師接手授課…"
              :disabled="teacherChangeSubmitting"
            />
          </div>
          <label class="lr-teacher-change-scope">
            <input v-model="teacherChangeForm.update_class" type="checkbox" :disabled="teacherChangeSubmitting">
            同時更換此課程的授課老師（影響後續所有堂次）
          </label>
          <Alert v-if="teacherChangeError" tone="danger">
            <p class="tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ teacherChangeError }}</p>
          </Alert>
          <DialogFooter class="tw:border-t tw:pt-3">
            <DialogClose as-child>
              <Button type="button" variant="outline" :class="control.row" :disabled="teacherChangeSubmitting">取消</Button>
            </DialogClose>
            <Button type="submit" :class="control.row" :disabled="teacherChangeSubmitting || teacherListStatus !== 'ready' || !teacherOptions.length" :aria-busy="teacherChangeSubmitting || undefined">
              {{ teacherChangeSubmitting ? '更新中…' : '確認更換老師' }}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <!-- ======== Modal Form ======== -->
    <Dialog :open="showModal" @update:open="open => !open && closeModal()">
      <DialogContent
        :show-close-button="false"
        class="lr-modal lr-modal--learning-form tw:flex tw:max-h-[90dvh] tw:flex-col tw:gap-0 tw:overflow-hidden tw:p-0 tw:max-sm:top-auto tw:max-sm:bottom-[env(safe-area-inset-bottom,0px)] tw:max-sm:left-0 tw:max-sm:max-h-[calc(100dvh-env(safe-area-inset-bottom,0px)-12px)] tw:max-sm:max-w-full tw:max-sm:translate-none tw:max-sm:rounded-b-none tw:sm:max-w-[min(45rem,calc(100%-2rem))]"
        @interact-outside.prevent
        @open-auto-focus="focusEditorOnOpen"
        @close-auto-focus="restoreEditorFocus"
      >
        <!-- Modal Header -->
        <DialogHeader class="tw:shrink-0 tw:flex-row tw:flex-wrap tw:items-center tw:justify-between tw:gap-1 tw:border-b tw:border-border tw:px-5 tw:py-3 tw:text-left tw:sm:px-7 tw:sm:py-4">
          <DialogTitle class="tw:min-w-0 tw:text-tpl-list">
            {{ isEditing ? (isReadOnly ? '檢視評量' : '編輯評量') : '新增學習評量' }}<span v-if="_activeRecordRef?.session_number" class="lr-modal-session-num">第{{ _activeRecordRef.session_number }}堂</span>
          </DialogTitle>
          <DialogDescription class="tw:sr-only">查看這堂課的評量與教學紀錄。</DialogDescription>
          <div class="lr-modal-header-actions">
            <button
              v-if="isReadOnly"
              type="button"
              class="lr-download-btn"
              :disabled="downloadingPng"
              :aria-label="downloadingPng ? '下載中' : '下載圖檔'"
              @click="downloadSingleRecord"
              title="下載圖檔"
            >
              <span class="material-symbols-outlined" aria-hidden="true">download</span>
              <span class="lr-download-label">{{ downloadingPng ? '下載中…' : '下載圖檔' }}</span>
            </button>
            <DialogClose as-child>
              <Button ref="editorCloseButton" type="button" variant="ghost" class="tw:size-11 tw:p-0" aria-label="關閉評量">
                <X aria-hidden="true" />
              </Button>
            </DialogClose>
          </div>
        </DialogHeader>

        <!-- 固定在標題下方，避免捲動時與表頭重疊或被捲出視野（手機尤甚） -->
        <div
          v-if="draftStatusText && !isReadOnly"
          class="lr-draft-bar lr-draft-bar--modal-anchor"
          :class="{ 'lr-draft-bar--error': draftSaveError }"
        >
          <span class="material-symbols-outlined lr-draft-bar-icon">{{ draftSaveError ? 'warning' : 'edit_note' }}</span>
          <span class="lr-draft-bar-text">{{ draftStatusText }}</span>
          <button v-if="!draftSaveError" type="button" class="lr-draft-bar-clear" @click="clearDraft" title="清除草稿">清除草稿</button>
        </div>

        <form @submit.prevent="submitForm" class="lr-form lr-form--stacked">
          <div class="lr-form-scroll">
          <!-- Section 1: 基本資訊 -->
          <div class="lr-form-section">
            <h4 class="lr-form-section-title">基本資訊</h4>
            <div class="lr-form-grid">
              <div class="form-group">
                <label>{{ isTeacher ? '學生' : '選擇學生' }} <span class="lr-required">*</span></label>
                <template v-if="isTeacher">
                  <div class="lr-readonly-field">{{ currentStudentName }}</div>
                </template>
                <SearchableSelect
                  v-else
                  v-model="form.StudentID"
                  :options="studentOptions"
                  :disabled="isReadOnly || isEditing"
                  placeholder="搜尋並選擇學生..."
                />
              </div>
              <div class="form-group">
                <label>授課老師 <span class="lr-required">*</span></label>
                <template v-if="isTeacher">
                  <div class="lr-readonly-field">{{ currentTeacherName }}</div>
                </template>
                <SearchableSelect
                  v-else
                  v-model="form.TeacherID"
                  :options="teacherOptions"
                  :disabled="isReadOnly"
                  placeholder="搜尋並選擇老師..."
                />
              </div>
              <div class="form-group">
                <label :for="isTeacher ? undefined : 'lr-editor-subject'">授課科目 <span class="lr-required">*</span></label>
                <div v-if="isTeacher" class="lr-readonly-field">{{ form.Subject || '—' }}</div>
                <select v-else id="lr-editor-subject" v-model="form.Subject" :class="editorTextField" :disabled="isReadOnly">
                  <option value="">請選擇科目</option>
                  <option v-for="s in subjectList" :key="s" :value="s">{{ s }}</option>
                </select>
              </div>
              <div class="form-group">
                <label :for="isTeacher ? undefined : 'lr-editor-date'">上課日期 <span class="lr-required">*</span></label>
                <div v-if="isTeacher" class="lr-readonly-field">{{ form.SessionDate || '—' }}</div>
                <input v-else id="lr-editor-date" v-model="form.SessionDate" :class="editorTextField" type="date" :disabled="isReadOnly || isSessionDateLocked">
              </div>
              <template v-if="isSessionTimeLocked">
                <div class="form-group">
                  <label>開始時間 <span class="lr-lock-badge"><span class="material-symbols-outlined" style="font-size:12px;vertical-align:-1px">lock</span> 已帶入</span></label>
                  <div class="lr-readonly-time" :title="formatTimeForDisplay(form.StartTime)">
                    <span class="material-symbols-outlined" style="font-size:15px;color:var(--ds-warning);flex-shrink:0">schedule</span>
                    {{ formatTimeForDisplay(form.StartTime) }}
                  </div>
                </div>
                <div class="form-group">
                  <label>結束時間 <span class="lr-lock-badge"><span class="material-symbols-outlined" style="font-size:12px;vertical-align:-1px">lock</span> 已帶入</span></label>
                  <div class="lr-readonly-time" :title="formatTimeForDisplay(form.EndTime)">
                    <span class="material-symbols-outlined" style="font-size:15px;color:var(--ds-warning);flex-shrink:0">schedule</span>
                    {{ formatTimeForDisplay(form.EndTime) }}
                  </div>
                </div>
              </template>
              <template v-else>
                <div class="form-group">
                  <label for="lr-editor-start">開始時間</label>
                  <input id="lr-editor-start" v-model="form.StartTime" :class="editorTextField" type="time" @change="onStartTimeChange" :disabled="isReadOnly">
                </div>
                <div class="form-group">
                  <label for="lr-editor-end">結束時間</label>
                  <input id="lr-editor-end" v-model="form.EndTime" :class="editorTextField" type="time" :disabled="isReadOnly">
                </div>
              </template>
              <p v-if="isSessionTimeLocked" class="lr-time-lock-note lr-time-lock-note--inline">
                <span class="material-symbols-outlined" style="font-size:13px;vertical-align:-2px;margin-right:3px">info</span>
                上課時間已依課程／排課堂次帶入，無法手動更改。
              </p>
            </div>
          </div>

          <!-- Section 2: 作業與進度 -->
          <div class="lr-form-section">
            <h4 class="lr-form-section-title">作業與進度</h4>
            <div v-if="previousCheck?.next_check" class="lr-prev-summary lr-prev-check" data-testid="lr-prev-check">
              <div id="lr-editor-prev-check" class="lr-prev-summary-head">
                <span aria-hidden="true" class="material-symbols-outlined">fact_check</span>
                <span>上次約定驗收：{{ previousCheck.next_check }}（{{ formatMonthDay(previousCheck.session_date) }}）</span>
              </div>
              <div class="lr-radio-group" data-group="check-result" role="radiogroup" aria-labelledby="lr-editor-prev-check">
                <label v-for="opt in CHECK_RESULT_OPTIONS" :key="opt.value" class="lr-radio" :data-value="opt.value">
                  <input :checked="form.CheckResult === opt.value" type="radio" name="learning-check-result" :value="opt.value" :disabled="isReadOnly" @change="onCheckResultPicked(opt.value)">
                  {{ opt.label }}
                </label>
                <Button v-if="form.CheckResult && !isReadOnly" variant="ghost" type="button" class="tw:min-h-11 tw:text-[length:var(--tpl-text-caption)]" data-testid="lr-check-clear" @click="clearCheckResult">清除</Button>
              </div>
            </div>
            <div class="lr-prev-summary" aria-live="polite">
              <div class="lr-prev-summary-head">
                <span class="material-symbols-outlined">history</span>
                <span>上一堂摘要</span>
              </div>
              <div v-if="previousSummaryLoading" class="lr-prev-summary-state">載入上一堂資料中…</div>
              <div v-else-if="previousSummaryError" class="lr-prev-summary-state lr-prev-summary-state--error">
                {{ previousSummaryError }}
              </div>
              <div v-else-if="previousLessonSummary" class="lr-prev-summary-body">
                <div class="lr-prev-summary-meta">
                  <span>{{ previousLessonSummary.session_date || '—' }}</span>
                  <span>授課老師：{{ previousLessonSummary.teacher_name || '未指派' }}</span>
                  <span v-if="previousLessonSummary.is_substitute" class="lr-prev-summary-chip">代課</span>
                </div>
                <div class="lr-prev-summary-row">
                  <strong>上次作業</strong>
                  <span>{{ homeworkStatusLabel(previousLessonSummary.homework_status) }}</span>
                </div>
                <div class="lr-prev-summary-row">
                  <strong>週考成績</strong>
                  <span>{{ previousLessonSummary.quiz_score || '—' }}</span>
                </div>
                <div class="lr-prev-summary-row">
                  <strong>授課進度</strong>
                  <span>{{ previousLessonSummary.progress || '—' }}</span>
                </div>
                <div class="lr-prev-summary-row">
                  <strong>作業範圍</strong>
                  <span>{{ previousLessonSummary.next_homework || '—' }}</span>
                </div>
              </div>
              <div v-else class="tw:space-y-1 tw:text-tpl-caption tw:text-tpl-secondary">
                <p class="tw:font-semibold tw:text-foreground">尚無上一堂評量資料</p>
                <p>這可能是該課程第一堂，或前一堂評量尚未經主任審核通過。</p>
              </div>
            </div>
            <div class="form-group">
              <div id="lr-editor-homework" class="lr-editor-label">上次作業</div>
              <div class="lr-radio-group" data-group="homework" role="group" aria-labelledby="lr-editor-homework">
                <label class="lr-radio" data-value="completed">
                  <input v-model="form.HomeworkStatus" type="radio" name="learning-homework" value="completed" :disabled="isReadOnly">
                  <span aria-hidden="true" class="material-symbols-outlined lr-radio-icon">check_circle</span> 已完成
                </label>
                <label class="lr-radio" data-value="partial">
                  <input v-model="form.HomeworkStatus" type="radio" name="learning-homework" value="partial" :disabled="isReadOnly">
                  <span aria-hidden="true" class="material-symbols-outlined lr-radio-icon">hourglass_top</span> 部分完成
                </label>
                <label class="lr-radio" data-value="incomplete">
                  <input v-model="form.HomeworkStatus" type="radio" name="learning-homework" value="incomplete" :disabled="isReadOnly">
                  <span aria-hidden="true" class="material-symbols-outlined lr-radio-icon">cancel</span> 未完成
                </label>
                <label class="lr-radio" data-value="missing">
                  <input v-model="form.HomeworkStatus" type="radio" name="learning-homework" value="missing" :disabled="isReadOnly">
                  <span aria-hidden="true" class="material-symbols-outlined lr-radio-icon">help</span> 未攜帶
                </label>
              </div>
            </div>
            <div class="form-group">
              <label for="lr-editor-quiz">週考成績</label>
              <Input
                id="lr-editor-quiz"
                v-model="form.QuizScore"
                :class="editorTextField"
                type="text"
                :readonly="isReadOnly"
                maxlength="32"
                :aria-describedby="isReadOnly ? undefined : 'lr-editor-quiz-hint'"
              />
              <p v-if="!isReadOnly" id="lr-editor-quiz-hint" class="lr-editor-hint">可填分數，也可填「缺考」或「待補考」。</p>
            </div>
            <div class="form-group">
              <label for="lr-editor-progress">授課進度</label>
              <Textarea id="lr-editor-progress" v-model="form.Progress" :class="editorTextField" rows="3" :readonly="isReadOnly" placeholder="紀錄本次上課內容..." />
              <div v-if="!isReadOnly" class="lr-phrase-row lr-phrase-row--hscroll">
                <Button v-for="p in templatePhrases.Progress" :key="p" class="lr-phrase-btn tw:h-auto tw:whitespace-normal tw:text-[length:var(--tpl-text-caption)]" variant="outline" type="button" @click="insertPhrase('Progress', p)">{{ p }}</Button>
              </div>
            </div>
            <div class="form-group">
              <label for="lr-editor-stuck">卡在哪裡</label>
              <Textarea id="lr-editor-stuck" v-model="form.StuckPoints" :class="editorTextField" rows="2" :readonly="isReadOnly" maxlength="2000" placeholder="這堂卡住的觀念或題型..." />
            </div>
            <div class="form-group">
              <label for="lr-editor-remedy">這次怎麼補強</label>
              <Textarea id="lr-editor-remedy" v-model="form.Remedy" :class="editorTextField" rows="2" :readonly="isReadOnly" maxlength="2000" placeholder="用了什麼方法補強..." />
            </div>
            <div class="form-group">
              <label for="lr-editor-next-check">下次要驗收什麼</label>
              <Textarea id="lr-editor-next-check" v-model="form.NextCheck" :class="editorTextField" rows="2" :readonly="isReadOnly" maxlength="2000" placeholder="下一堂開頭要確認學生會的一件事..." />
              <p v-if="!isReadOnly" class="lr-editor-hint">家長看不到這三欄；產生學習報告時會帶進草稿。</p>
            </div>
            <LessonPlanUnits ref="planUnitsRef" :class-session-id="form.ClassSessionID" :disabled="isReadOnly" :restore-ids="draftPlanUnitIds" @change="saveDraftThrottled" />
            <div class="form-group">
              <label for="lr-editor-next-homework">本次作業範圍</label>
              <Textarea id="lr-editor-next-homework" v-model="form.NextHomework" :class="editorTextField" rows="2" :readonly="isReadOnly" placeholder="指定本次作業範圍..." />
              <div v-if="!isReadOnly" class="lr-phrase-row lr-phrase-row--hscroll">
                <Button v-for="p in templatePhrases.NextHomework" :key="p" class="lr-phrase-btn tw:h-auto tw:whitespace-normal tw:text-[length:var(--tpl-text-caption)]" variant="outline" type="button" @click="insertPhrase('NextHomework', p)">{{ p }}</Button>
              </div>
            </div>
            <div class="form-group">
              <label for="lr-editor-next-quiz">下次週考範圍</label>
              <Textarea id="lr-editor-next-quiz" v-model="form.NextWeekTestScope" :class="editorTextField" rows="2" :readonly="isReadOnly" placeholder="指定下次週考範圍..." />
              <div v-if="!isReadOnly" class="lr-phrase-row lr-phrase-row--hscroll">
                <Button v-for="p in templatePhrases.NextWeekTestScope" :key="p" class="lr-phrase-btn tw:h-auto tw:whitespace-normal tw:text-[length:var(--tpl-text-caption)]" variant="outline" type="button" @click="insertPhrase('NextWeekTestScope', p)">{{ p }}</Button>
              </div>
            </div>
          </div>

          <!-- Section 3: 上課狀況 -->
          <div class="lr-form-section">
            <h4 class="lr-form-section-title">上課狀況與評語</h4>
            <div class="form-group">
              <div id="lr-editor-performance" class="lr-editor-label">上課狀況</div>
              <div class="lr-radio-group" data-group="performance" role="group" aria-labelledby="lr-editor-performance">
                <label class="lr-radio" data-value="good">
                  <input v-model="form.Performance" type="radio" name="learning-performance" value="good" :disabled="isReadOnly">
                  <span aria-hidden="true" class="material-symbols-outlined lr-radio-icon">sentiment_satisfied</span> 良好
                </label>
                <label class="lr-radio" data-value="average">
                  <input v-model="form.Performance" type="radio" name="learning-performance" value="average" :disabled="isReadOnly">
                  <span aria-hidden="true" class="material-symbols-outlined lr-radio-icon">sentiment_neutral</span> 普通
                </label>
                <label class="lr-radio" data-value="bad">
                  <input v-model="form.Performance" type="radio" name="learning-performance" value="bad" :disabled="isReadOnly">
                  <span aria-hidden="true" class="material-symbols-outlined lr-radio-icon">sentiment_dissatisfied</span> 不良
                </label>
              </div>
            </div>
            <div class="form-group">
              <label for="lr-editor-comment">學習進度與家長溝通</label>
              <Textarea id="lr-editor-comment" v-model="form.Comment" :class="editorTextField" rows="4" :readonly="isReadOnly" placeholder="綜合評語與聯絡事項..." />
              <div v-if="!isReadOnly" class="lr-phrase-row lr-phrase-row--hscroll lr-phrase-row--comment">
                <Button v-for="p in visibleCommentPhrases" :key="p" class="lr-phrase-btn tw:h-auto tw:whitespace-normal tw:text-[length:var(--tpl-text-caption)]" variant="outline" type="button" @click="insertPhrase('Comment', p)">{{ p }}</Button>
                <Button
                  v-if="commentExtraCount > 0"
                  class="lr-phrase-btn lr-phrase-toggle tw:h-auto tw:whitespace-normal tw:text-[length:var(--tpl-text-caption)]"
                  variant="outline"
                  type="button"
                  :aria-expanded="showAllCommentPhrases ? 'true' : 'false'"
                  @click="showAllCommentPhrases = !showAllCommentPhrases"
                >
                  {{ showAllCommentPhrases ? '收合選項' : `顯示更多 ${commentExtraCount} 個` }}
                </Button>
              </div>
            </div>
            <div v-if="_activeRecordRef?.parent_feedback" class="lr-parent-feedback-box" :class="{ 'lr-parent-feedback-box--reply-mode': replyMode }">
              <div class="lr-parent-feedback-title">{{ replyMode ? '回覆家長' : '家長留言' }}</div>
              <div class="lr-parent-feedback-content">{{ _activeRecordRef.parent_feedback.content }}</div>
              <div class="lr-parent-feedback-time">更新：{{ formatParentFeedbackTime(_activeRecordRef.parent_feedback.updated_at) }}</div>

              <!-- 回覆對話串（家長看得到，與下方內部「主任評語」嚴格區隔）-->
              <div v-if="_activeRecordRef.parent_feedback.replies?.length" class="lr-feedback-replies">
                <div
                  v-for="rep in _activeRecordRef.parent_feedback.replies"
                  :key="'lrfr-' + rep.id"
                  :class="['lr-feedback-reply', rep.author_role === 'parent' ? 'is-parent' : 'is-staff']"
                >
                  <div class="lr-feedback-reply-who">
                    {{ rep.author_role === 'parent' ? '家長' : (rep.author_name || (rep.author_role === 'director' ? '主任' : '老師')) }}
                    <span class="lr-feedback-reply-time">{{ formatParentFeedbackTime(rep.created_at) }}</span>
                  </div>
                  <div class="lr-feedback-reply-body">{{ rep.content }}</div>
                </div>
              </div>

              <!-- 回覆家長輸入（老師與主任皆可，家長可見）-->
              <div class="lr-feedback-reply-form">
                <label class="lr-feedback-reply-label">回覆家長（家長看得到）</label>
                <textarea
                  ref="feedbackReplyTextareaEl"
                  v-model="feedbackReplyDraft"
                  rows="2"
                  maxlength="1000"
                  placeholder="例如：謝謝家長的留言，我們這週會加強單字默寫，下次小考再觀察。"
                ></textarea>
                <div class="lr-teacher-comment-actions">
                  <span v-if="feedbackReplyError" class="lr-teacher-comment-error">{{ feedbackReplyError }}</span>
                  <button
                    type="button"
                    class="ghost small"
                    :disabled="feedbackReplySaving || feedbackDismissSaving"
                    @click="dismissFeedbackAwaiting"
                  >
                    {{ feedbackDismissSaving ? '處理中...' : '標記不需回覆' }}
                  </button>
                  <button type="button" class="primary small" :disabled="feedbackReplySaving || feedbackDismissSaving || !feedbackReplyDraft.trim()" @click="submitFeedbackReply">
                    {{ feedbackReplySaving ? '送出中...' : '送出回覆' }}
                  </button>
                </div>
              </div>
            </div>
            <div v-if="form.id && (isDirectorRole || _activeRecordRef?.teacher_comment)" class="lr-teacher-comment-box">
              <div class="lr-teacher-comment-title">
                主任內部評語
                <span class="lr-teacher-comment-author">僅教職員看得到，家長不會看到</span>
                <span v-if="_activeRecordRef?.teacher_comment?.author_name" class="lr-teacher-comment-author">
                  {{ _activeRecordRef.teacher_comment.author_name }}
                </span>
              </div>
              <template v-if="isDirectorRole">
                <textarea
                  v-model="teacherCommentContent"
                  rows="3"
                  maxlength="500"
                  placeholder="給老師的內部評語，不會顯示給家長..."
                ></textarea>
                <div class="lr-teacher-comment-actions">
                  <span v-if="teacherCommentError" class="lr-teacher-comment-error">{{ teacherCommentError }}</span>
                  <span v-else-if="_activeRecordRef?.teacher_comment?.updated_at" class="lr-teacher-comment-time">
                    更新：{{ formatParentFeedbackTime(_activeRecordRef.teacher_comment.updated_at) }}
                  </span>
                  <button type="button" class="primary small" :disabled="teacherCommentSaving" @click="saveTeacherComment">
                    {{ teacherCommentSaving ? '儲存中...' : '儲存主任評語' }}
                  </button>
                </div>
              </template>
              <template v-else>
                <div class="lr-teacher-comment-content">{{ _activeRecordRef.teacher_comment.content }}</div>
                <div class="lr-teacher-comment-time">更新：{{ formatParentFeedbackTime(_activeRecordRef.teacher_comment.updated_at) }}</div>
              </template>
            </div>
          </div>

          <!-- Status Context -->
          <div v-if="(form.Status === 'rejected' || form.Status === 'changes_requested') && (form.ReviewNote || '').trim() !== (_activeRecordRef?.teacher_comment?.content ?? null)" class="lr-reject-note">
            <div class="lr-reject-note-title">
              {{ form.Status === 'rejected' ? '退回原因' : '需修改說明' }}
            </div>
            <p>{{ form.ReviewNote || '（無說明）' }}</p>
          </div>

          <div v-if="form.id && _activeRecordRef?.author_snapshot_count > 0" class="lr-reject-note" role="note" data-testid="lr-author-snapshot-note">
            <p>原內容已保存，請新老師重填</p>
            <Button v-if="isDirectorRole" type="button" variant="outline" :class="control.row" @click="openAuthorSnapshots">
              查看原作者內容（唯讀）
            </Button>
          </div>

          <div v-if="form.Status === 'approved' && form.id" class="lr-approved-note">
            <span class="lr-approved-badge">✓ 已核准</span>
            <span v-if="isTeacher">此評量已由主任核准，無法再修改。</span>
          </div>

          <div v-if="timeLockMessage && !forceReadOnly" class="lr-time-lock-note">{{ timeLockMessage }}</div>
          </div>
          <!-- Actions: fixed footer inside modal (mobile-safe; avoids overlap with sticky/chrome) -->
          <div class="lr-form-actions lr-form-actions--modal-footer">
            <DialogClose as-child>
              <Button type="button" variant="outline" :class="control.row">關閉</Button>
            </DialogClose>
            <Button v-if="isEditing && canRollbackApproval(_activeRecordRef)" type="button" variant="outline" :class="control.row" :disabled="isRollingBack(_activeRecordRef) || submitInFlight" @click="rollbackApproval(_activeRecordRef)">
              {{ isRollbackPending(_activeRecordRef) ? '處理中…' : '退回待審' }}
            </Button>
            <Button v-if="!isReadOnly" type="submit" :class="control.row" :disabled="submitInFlight || isRollingBack(_activeRecordRef)">
              {{ submitInFlight ? '儲存中…' : (isEditing ? '儲存變更' : '提交評量') }}
            </Button>
            <p v-if="rollbackIssue(_activeRecordRef)" class="lr-time-lock-note" role="status">
              {{ rollbackIssue(_activeRecordRef) }}
              <button type="button" class="ghost" :disabled="isRollbackPending(_activeRecordRef)" @click="recheckRollback(_activeRecordRef)">重新查詢狀態</button>
            </p>
            <p v-if="submitError" class="lr-time-lock-note" role="alert">{{ submitError }}</p>
          </div>
        </form>
      </DialogContent>
    </Dialog>

    <!-- ===== Export Modal ===== -->
    <LearningRecordExportModal
      v-if="showExportModal"
      :branch-id="branchId"
      :student-id="historyStudent?.id"
      :student-name="historyStudent?.name || filters.student_name.trim()"
      :student-class-ids="targetStudentClassIds"
      :student-label="targetStudentLabel"
      :return-focus="exportTrigger"
      @close="showExportModal = false"
    />

    <!-- ===== Draft List Panel ===== -->
    <Dialog v-model:open="showDraftPanel">
      <DialogContent
        :show-close-button="false"
        class="lr-draft-panel tw:p-4"
        @close-auto-focus="restoreDraftPanelTrigger"
      >
        <DialogHeader class="tw:grid tw:grid-cols-[minmax(0,1fr)_auto] tw:items-start tw:gap-3 tw:text-left">
          <div>
            <DialogTitle class="tw:text-tpl-unit">未完成草稿</DialogTitle>
            <DialogDescription class="tw:mt-2 tw:text-tpl-caption tw:text-tpl-secondary">
              從課表點一筆課程開始填寫評量，中途離開時系統會自動儲存草稿。
            </DialogDescription>
          </div>
          <DialogClose as-child>
            <Button ref="draftPanelClose" type="button" variant="ghost" class="tw:size-11 tw:p-0" aria-label="關閉草稿">
              <X aria-hidden="true" />
            </Button>
          </DialogClose>
        </DialogHeader>
        <div class="lr-draft-panel-body">
          <p v-if="draftList.length === 0" class="lr-draft-empty">目前沒有未完成的草稿</p>
          <ul v-else class="lr-draft-items" role="list">
            <li v-for="d in draftList" :key="d.key" class="lr-draft-item">
              <div class="lr-draft-item-info">
                <div class="lr-draft-item-student">{{ d.studentName }}</div>
                <div class="lr-draft-item-meta">
                  <span v-if="d.subject" class="lr-draft-item-subject">{{ d.subject }}</span>
                  <span v-if="d.sessionDate">{{ d.sessionDate }}</span>
                  <span v-if="d.startTime">{{ d.startTime }}–{{ d.endTime }}</span>
                </div>
                <div class="lr-draft-item-time">儲存於 {{ formatDraftTime(d.savedAt) }}</div>
              </div>
              <Button
                type="button"
                variant="ghost"
                class="lr-draft-item-delete tw:size-11 tw:p-0"
                :aria-label="`清除「${draftLessonLabel(d)}」的草稿`"
                @click="requestDraftDeletion(d, $event)"
              >
                <Trash2 aria-hidden="true" />
              </Button>
            </li>
          </ul>
        </div>
      </DialogContent>
    </Dialog>
    <ConfirmDialog
      v-model:open="showDraftDelete"
      title="清除這份草稿？"
      :description="draftDeleteDescription"
      confirm-label="清除草稿"
      destructive
      @confirm="deleteDraftFromList"
      @close-auto-focus="restoreDraftDeleteTrigger"
    />

    <FormDialog
      class="tw:[&_[data-slot=dialog-header]]:pr-16"
      :open="Boolean(changeRequest)"
      :title="changeRequest?.batch ? '批次需修改' : '評量需修改'"
      :description="changeRequestDescription"
      submit-label="送出評語"
      :loading="changeRequestSaving"
      :dirty="Boolean(changeRequestDraft)"
      :submit-disabled="!changeRequestNote || changeRequestTooLong"
      @update:open="open => !open && resetChangeRequest()"
      @close-auto-focus="restoreChangeRequestFocus"
      @submit="submitChangeRequest"
    >
      <label for="lr-change-request-note" class="tw:mb-2 tw:block tw:text-tpl-label">主任評語</label>
      <Textarea
        id="lr-change-request-note"
        v-model="changeRequestDraft"
        class="tw:min-h-24 tw:text-tpl-body"
        rows="4"
        required
        :disabled="changeRequestSaving"
        :aria-invalid="changeRequestTooLong || undefined"
        aria-describedby="lr-change-request-note-limit"
      />
      <p id="lr-change-request-note-limit" class="tw:mt-2 tw:text-tpl-caption" :class="changeRequestTooLong ? 'tw:text-destructive' : 'tw:text-tpl-secondary'">
        最多 {{ CHANGE_REQUEST_NOTE_LIMIT }} 字
      </p>
      <Alert v-if="changeRequestError" tone="danger" class="tw:mt-3 tw:[overflow-wrap:anywhere]">
        {{ changeRequestError }}
      </Alert>
    </FormDialog>

    <!-- #3824: director/super_admin read-only view of the original author's saved body -->
    <Dialog :open="showAuthorSnapshots" @update:open="open => !open && closeAuthorSnapshots()">
      <DialogContent
        :show-close-button="false"
        class="lr-author-snapshots tw:p-4"
        @close-auto-focus="focusAuthorSnapshotsTrigger"
      >
        <DialogHeader class="tw:grid tw:grid-cols-[minmax(0,1fr)_auto] tw:items-start tw:gap-3 tw:text-left">
          <div>
            <DialogTitle class="tw:text-tpl-unit">原作者內容（唯讀）</DialogTitle>
            <DialogDescription class="tw:mt-2 tw:text-tpl-caption tw:text-tpl-secondary">
              評量更換授課老師前保存的內容。
            </DialogDescription>
          </div>
          <DialogClose as-child>
            <Button type="button" variant="ghost" class="tw:size-11 tw:p-0" aria-label="關閉原作者內容">
              <X aria-hidden="true" />
            </Button>
          </DialogClose>
        </DialogHeader>
        <div class="lr-author-snapshots-body">
          <p v-if="authorSnapshotsBusy" role="status" class="tw:text-tpl-body">載入中…</p>
          <Alert v-else-if="authorSnapshotsError" tone="danger">
            <p class="tw:text-tpl-body">{{ authorSnapshotsError }}</p>
            <Button type="button" variant="outline" class="tw:mt-2" :class="control.row" @click="loadAuthorSnapshots">
              重新載入
            </Button>
          </Alert>
          <p v-else-if="!authorSnapshots.length" class="tw:text-tpl-body">目前沒有已保存的原作者內容。</p>
          <article v-for="snap in authorSnapshots" :key="snap.id" class="lr-author-snapshot">
            <h4 class="tw:text-tpl-body tw:font-semibold">{{ snap.author_teacher_name }}</h4>
            <p class="tw:text-tpl-caption tw:text-tpl-secondary">{{ snap.created_at }}</p>
            <p v-if="snap.payload?.Content">{{ snap.payload.Content }}</p>
            <template v-for="[key, label] in AUTHOR_SNAPSHOT_FIELDS" :key="key">
              <p v-if="snap.payload?.[key]">{{ label }}：{{ snap.payload[key] }}</p>
            </template>
            <Button
              v-if="safeAttachmentHref(snap.payload?.AttachmentUrl)"
              as="a"
              :href="safeAttachmentHref(snap.payload.AttachmentUrl)"
              target="_blank"
              rel="noopener noreferrer"
              variant="outline"
              :class="control.row"
            >開啟附件</Button>
            <p v-if="snap.payload?.teacher_comment?.content">給家長的話：{{ snap.payload.teacher_comment.content }}</p>
          </article>
        </div>
      </DialogContent>
    </Dialog>

    <!-- Director: quick internal note to teacher (no full edit flow) -->
    <Dialog :open="showDirectorNoteModal" @update:open="requestDirectorNoteClose">
      <DialogContent
        :show-close-button="false"
        class="tw:max-h-[calc(100dvh-env(safe-area-inset-top)-env(safe-area-inset-bottom)-2rem)] tw:overflow-y-auto tw:p-4 tw:sm:max-w-lg"
        @close-auto-focus="focusDirectorNoteTrigger"
      >
        <DialogHeader class="tw:grid tw:grid-cols-[minmax(0,1fr)_auto] tw:items-start tw:gap-3 tw:text-left">
          <div class="tw:min-w-0">
            <DialogTitle class="tw:text-tpl-unit">主任給老師評語</DialogTitle>
            <DialogDescription class="tw:mt-2 tw:text-tpl-caption tw:text-tpl-secondary">
              內部留言，老師可見，不會顯示給家長。按「需修改」時寫的說明也會存在這裡，可補充或改寫，原審核狀態會保留。
            </DialogDescription>
          </div>
          <DialogClose as-child>
            <Button type="button" variant="ghost" class="tw:size-11 tw:p-0" aria-label="關閉主任評語" :disabled="directorNoteSaving">
              <X aria-hidden="true" />
            </Button>
          </DialogClose>
        </DialogHeader>
        <form class="tw:grid tw:min-w-0 tw:gap-3" @submit.prevent="submitDirectorNoteModal">
          <p v-if="directorNoteTarget" class="lr-director-note-context">
            <span>{{ directorNoteTarget.student_name }}</span>
            <span>{{ directorNoteTarget.SessionDate }} {{ directorNoteTarget.StartTime || '' }}</span>
            <span v-if="directorNoteTarget.teacher_name">{{ directorNoteTarget.teacher_name }}</span>
          </p>
          <div class="tw:grid tw:min-w-0 tw:gap-1">
            <label for="lr-director-note-text" class="tw:text-tpl-body tw:font-semibold">評語內容</label>
            <Textarea
              id="lr-director-note-text"
              v-model="directorNoteDraft"
              class="tw:text-tpl-body tw:md:text-tpl-body"
              rows="5"
              maxlength="500"
              placeholder="例如請補上週考錯題類型，或提醒下堂帶課本…"
              :disabled="directorNoteSaving"
            />
          </div>
          <Alert v-if="directorNoteError" tone="danger">
            <p class="tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ directorNoteError }}</p>
          </Alert>
          <DialogFooter class="tw:border-t tw:pt-3">
            <DialogClose as-child>
              <Button type="button" variant="outline" :class="control.row" :disabled="directorNoteSaving">取消</Button>
            </DialogClose>
            <Button type="submit" :class="control.row" :disabled="directorNoteSaving" :aria-busy="directorNoteSaving || undefined">
              {{ directorNoteSaving ? '儲存中…' : '儲存' }}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <!-- Page-level toast: must stay outside the modal (closeModal hides showModal). -->
    <Transition name="lr-toast">
      <div
        v-if="downloadToast"
        class="lr-download-toast lr-download-toast--page"
        :class="{ 'lr-toast-error': downloadToast.includes('失敗') }"
        role="status"
        aria-live="polite"
      >
        <span class="material-symbols-outlined">{{ downloadToast.includes('失敗') ? 'error' : 'check_circle' }}</span>
        {{ downloadToast }}
      </div>
    </Transition>
  </Tabs>
</template>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { shallowRef, ref, onMounted, onBeforeUnmount, reactive, computed, watch, nextTick } from 'vue';
import { safeHttpHref } from '../lib/safeHttpHref.js';
import { deleteRecordConfirmText } from '../lib/learningRecordDeleteConfirm.js';
import { isDirectorRole as roleIsDirector } from '../lib/roleCapabilities.js';
import { supabase } from '../supabase';
import LearningRecordExportModal from '../components/learning-records/LearningRecordExportModal.vue';
import LearningScheduleLesson from '../components/learning-records/LearningScheduleLesson.vue';
import SearchableSelect from '../components/SearchableSelect.vue';
import { ChevronDown, ChevronLeft, ChevronRight, ChevronUp, Eye, RefreshCw, Search, Trash2, X } from 'lucide-vue-next';
import { CollapsibleGroup, FilterChip, PageHeader, SectionCard, SelectionBar, control, pageTabs } from '../components/ui/page';
import { Button } from '../components/ui/button';
import { Checkbox } from '../components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../components/ui/dialog';
import { Alert } from '../components/ui/alert';
import { Input } from '../components/ui/input';
import { Textarea } from '../components/ui/textarea';
import { Tabs, TabsList, TabsTrigger } from '../components/ui/tabs';
import AtDisclosureCard from '../components/design-system/AtDisclosureCard.vue';
import ConfirmDialog from '../components/app-overlay/ConfirmDialog.vue';
import FormDialog from '../components/app-overlay/FormDialog.vue';
import { useToast } from '../composables/useToast';
import FeedbackInlinePreview from '../components/learning-records/FeedbackInlinePreview.vue';
import LearningRecordPreview from '../components/learning-records/LearningRecordPreview.vue';
import LessonPlanUnits from '../components/learning-records/LessonPlanUnits.vue';
import { trackAdoptionEvent } from '../lib/adoptionTelemetry';
import { formatParentFeedbackTime } from '../lib/parentFeedbackFormat';
import {
  fetchClassSessions,
  fetchSessionDates,
  materializedSessionsOnly,
  sessionDatesFromViewModels,
} from '../lib/classSessionsApi';
import { generateStudentCardPng, downloadBlob } from '../lib/learningRecordExport';
import { createPerfTracker } from '../lib/usePerformanceMetrics';
import perfFlags, { loadRemoteFlags } from '../lib/perfFlags';
import {
  buildTeacherClassParams,
  resolveLearningSessionState,
} from '../lib/sessionConsistency';
import { resolveLearningRecordsDefaultWindowStart } from '../lib/learningRecordsWindow';
import { resolveDeepLinkBranchId, shouldLiftDefaultWindowForDate, feedbackFocusState, feedbackFilterTransition } from '../lib/learningRecordTarget';
import { compareLearningRecords } from '../lib/learningRecordSort';
import { deduplicateLearningRecordSessions, selectFormDaySession, pickSessionRecord, sessionRecordId } from '../lib/learningRecordSessionPolicy';
import {
  resolveLearningRecordViewDefaults,
  resolveLearningRecordViewMode,
  resolveLearningRecordViewModeOptions,
} from '../lib/learningRecordViewPreferences';
import {
  fillStatusLabel,
  reviewStatusLabel,
} from '../lib/learningRecordStatusLabels';
import {
  addMinutesToTime,
  dayOfWeekFromYmd,
  formatLocalDate,
  localTodayYmd,
} from '../lib/learningRecordDate';
import {
  saveDraft as _saveDraftToStorage,
  loadDraft as _loadDraftFromStorage,
  applyDraftToForm,
  clearDraft as _clearDraftFromStorage,
  listDrafts as _listDraftsFromStorage,
  removeDraftByKey,
  pruneOldDrafts,
} from '../lib/learningRecordDrafts';
import { createLearningRecordSaver } from '../composables/useLearningRecordSave';
import { applyLearningStudent, matchesLearningStudent } from '../lib/learningRecordStudent';
import { useSelection } from '../composables/useSelection';
import { createLearningRecordReadLane, useLearningRecordRollback } from '../composables/useLearningRecordRollback';

const props = defineProps(['branchId', 'userRole', 'userId', 'targetRecordId', 'targetSession', 'targetStudentId', 'targetStudentName', 'targetUnfilled', 'feedbackFocusToken']);
const editorTextField = 'lr-editor-entry tw:text-[length:var(--tpl-text-body)] tw:md:text-[length:var(--tpl-text-body)]';
const emit = defineEmits(['feedback-read', 'clear-target-student']);

const feedbackPreviewOpen = ref(new Set());
const recentlyReadFeedbackIds = ref(new Set());
const toggleFeedbackPreview = (record) => {
  const id = record.id;
  if (feedbackPreviewOpen.value.has(id)) {
    feedbackPreviewOpen.value.delete(id);
  } else {
    feedbackPreviewOpen.value.add(id);
    markParentFeedbackRead(record);
  }
  feedbackPreviewOpen.value = new Set(feedbackPreviewOpen.value);
};

const perf = createPerfTracker('LearningRecordsPage');

const isTeacher = computed(() => props.userRole === 'teacher');
const isDirectorRole = computed(() => roleIsDirector(String(props.userRole || '')));
const initialViewportWidth = typeof window !== 'undefined' ? window.innerWidth : 1280;
const initialViewDefaults = resolveLearningRecordViewDefaults({
  viewportWidth: initialViewportWidth,
  savedViewMode: typeof window !== 'undefined' ? window.localStorage.getItem('lr_view_mode') : null,
});
const showContentPreview = ref(initialViewDefaults.showContentPreview);

const records = ref([]);
const recordsPagination = ref({ currentPage: 1, lastPage: 1, total: 0, loading: false });
// 首次請求完成前（含取 token 的空檔）不可顯示「目前沒有…」的空狀態。
const recordsSettled = ref(false);
const viewMode = ref(initialViewDefaults.viewMode);
watch(viewMode, (mode) => window.localStorage.setItem('lr_view_mode', mode));
const isNarrowViewport = ref(initialViewportWidth <= 640);
const effectiveViewMode = computed(() => resolveLearningRecordViewMode({
  viewportWidth: isNarrowViewport.value ? 640 : 641,
  viewMode: viewMode.value,
}));
// 手機固定卡片：只顯示選了會生效的模式，避免主任看到按了沒反應的「列表」(in-app #417)。
const availableViewModes = computed(() => resolveLearningRecordViewModeOptions({
  viewportWidth: isNarrowViewport.value ? 640 : 641,
}));
const updateViewportMode = () => {
  isNarrowViewport.value = window.innerWidth <= 640;
};
/** 是否正在執行「載入全部」的自動多頁輪詢。 */
const loadingAll = ref(false);
const recordsLoadError = ref('');
const showModal = ref(false);
const editorCloseButton = shallowRef(null);
let editorTrigger = null;
const scheduleActionTrigger = shallowRef(null);
const scheduleOpenErrorKey = ref(null);
let scheduleOpenController = null;
const isEditing = ref(false);
// 從課表點選堂次開啟評量表時設為該 ClassSessionID（無 csId 則為 -1），用於阻擋 form watch 的 applyTeacherFormDefaults 覆蓋（Bug fix 2026-04-18）
const _openedFromScheduleSession = ref(0);
const showChangeTeacherModal = ref(false);
const showDraftPanel = ref(false);
const showDraftDelete = ref(false);
const draftList = ref([]);
const draftPanelClose = shallowRef(null);
const draftToDelete = ref(null);
let draftPanelTrigger = null;
let draftDeleteTrigger = null;
const draftLessonLabel = (draft) => [
  draft.studentName,
  draft.subject,
  draft.sessionDate,
  [draft.startTime, draft.endTime].filter(Boolean).join('–'),
].filter(Boolean).join(' · ');
const draftDeleteDescription = computed(() => {
  const draft = draftToDelete.value;
  if (!draft) return '';
  return `「${draftLessonLabel(draft)}」的未完成草稿清除後就無法復原。`;
});
const draftStatusText = ref('');
const draftSaveError = ref(false);
const submitInFlight = ref(false);
const submitError = ref('');
const contextEpoch = ref(0);
const ownerEpoch = ref(0);
let recordsRequestEpoch = 0;
let countsRequestEpoch = 0;
const readScope = () => JSON.stringify([props.userId, props.branchId, props.userRole, ownerEpoch.value]);
const runRecordsRead = createLearningRecordReadLane(readScope);
const runCountsRead = createLearningRecordReadLane(readScope);
const draftScope = ref(null);
const saveLearningRecord = createLearningRecordSaver();
const _draftThrottleTimer = ref(null);
const teacherChangeSubmitting = ref(false);
const teacherChangeError = ref('');
const teacherChangesRefreshing = reactive(new Map());
let teacherChangeTrigger = null;
const teacherList = ref([]);
const teacherListStatus = ref('loading');
const studentList = ref([]);
const courseList = ref([]);
const teacherSchedule = shallowRef(null);
const teacherScheduleLoading = ref(true);
const teacherScheduleError = ref(false);
let teacherScheduleRequest = 0;
const teacherClassList = computed(() => teacherSchedule.value?.rows || []);
const sessionDatesByClassId = computed(() => teacherSchedule.value?.byClass || {});
/** Director: class-sessions keyed by student_class id (for form time binding). */
const directorSessionsByClassId = ref({});
/** Director 新增：時間已由課程／堂次帶入，與 ClassSessionID>0 一併鎖定。 */
const formTimesFromBinding = ref(false);
const filters = reactive({ student_name: '', teacher_name: '', start_date: '', end_date: '', subject: '' });

/**
 * 使用者是否已明確點「查看全部歷史」解除預設時間窗口（近 90 天）。
 * 一旦解除即不再自動注入 start_date，直到使用者清除篩選條件或重新整理。
 */
const defaultWindowDisabled = ref(false);

/**
 * 計算當下應注入的預設時間窗口 start_date（YYYY-MM-DD），若不套用窗口則回 ''。
 * 套用條件（所有條件同時成立時才套用）：
 *   1) perfFlags.LR_DEFAULT_WINDOW_DAYS > 0（.env 可關閉）
 *   2) 使用者尚未手動設定 filters.start_date
 *   3) 使用者尚未點「查看全部歷史」解除窗口（defaultWindowDisabled=false）
 *   4) 目前 tab 不是「待審」或「需修改」（pending / changes_requested）——
 *      豁免規則參考 Jira Kanban：未完成工作永不受時間窗口隱藏。
 */
const resolvedDefaultWindowStart = computed(() => {
  const days = Number(perfFlags.LR_DEFAULT_WINDOW_DAYS || 0);
  return resolveLearningRecordsDefaultWindowStart({
    days,
    startDate: filters.start_date,
    defaultWindowDisabled: defaultWindowDisabled.value,
    isTeacher: isTeacher.value,
    teacherFilterTab: teacherFilterTab.value,
    teacherPriorityFilter: teacherPriorityFilter.value,
    reviewTab: reviewTab.value,
    feedbackFilter: feedbackFilter.value,
    now: new Date(),
  });
});

/** 當下是否正在套用預設時間窗口（用於顯示 badge）。 */
const isUsingDefaultWindow = computed(() => !!resolvedDefaultWindowStart.value);

/** Badge 顯示用的天數文案。 */
const defaultWindowDays = computed(() => Number(perfFlags.LR_DEFAULT_WINDOW_DAYS || 0));

/**
 * 解除預設時間窗口：點「查看全部歷史」或空狀態「查看更早記錄」時呼叫。
 * 保持其他 filter 不變，只讓本次 session 不再自動注入 start_date。
 */
const clearDefaultWindow = () => {
  defaultWindowDisabled.value = true;
  fetchRecords();
};

/**
 * 科目取值 — 按優先序 fallback（與 ParentPortal.vue 一致），空值歸類為「未分類」。
 */
const recordSubjectKey = (record) => {
  const raw = record?.student_class_label ?? record?.Subject ?? record?.subject ?? record?.SubjectName ?? '';
  const key = String(raw).trim();
  return key || '未分類';
};

/** 日期 range 防呆：起始 > 結束時不送 API。 */
const dateRangeError = computed(() => {
  if (filters.start_date && filters.end_date && filters.start_date > filters.end_date) {
    return '起始日期需早於或等於結束日期';
  }
  return '';
});

/** 科目下拉選項：以目前已載入的 records 去重，zh-Hant 排序（「未分類」排最後）。 */
const availableSubjects = computed(() => {
  const set = new Set();
  for (const r of records.value || []) set.add(recordSubjectKey(r));
  const collator = new Intl.Collator('zh-Hant');
  return Array.from(set).sort((a, b) => {
    if (a === '未分類' && b !== '未分類') return 1;
    if (b === '未分類' && a !== '未分類') return -1;
    return collator.compare(a, b);
  });
});

/** 目前已載入 records 的最舊 SessionDate，供「載入更多」提示用。 */
const loadedOldestDate = computed(() => {
  const dates = (records.value || []).map(r => String(r?.SessionDate || '')).filter(Boolean);
  if (!dates.length) return '';
  return dates.reduce((min, d) => (d < min ? d : min));
});

// #4529 A: 待補評量's course-id scope (declared before hasActiveFilters, which counts it).
const unfilledTarget = props.targetUnfilled || null;
const targetStudentClassIds = ref(unfilledTarget?.studentClassIds?.length ? [...unfilledTarget.studentClassIds] : []);
const fillRateAttendance = ref(Boolean(unfilledTarget?.startDate && unfilledTarget?.endDate));
const targetStudentLabel = ref(targetStudentClassIds.value.length ? String(unfilledTarget.label || '') : '');
const historyStudent = ref(null);
/** 是否有啟用中的篩選條件，供空狀態 CTA 與清除按鈕用。 */
const hasActiveFilters = computed(() =>
  !!(historyStudent.value || filters.student_name || filters.teacher_name.trim() || filters.start_date || filters.end_date || filters.subject
    || targetStudentClassIds.value.length)
);

/** 啟用中的篩選項目數，顯示在標題列 badge（不計 status，已由上方 tab 處理）。 */
const activeFilterCount = computed(() => {
  let n = 0;
  if (filters.student_name || historyStudent.value) n++;
  if (filters.teacher_name.trim()) n++;
  if (filters.start_date || filters.end_date) n++;
  if (filters.subject) n++;
  return n;
});

const reviewTab = ref('pending');
// Teachers land on actionable assessment work first; historical/approved rows
// remain available through the explicit status tabs below.
const teacherFilterTab = ref('pending');
const teacherPriorityFilter = ref('all');
const feedbackFilter = ref('all');
const pageMode = ref('records'); // 'records' | 'parent_messages'
// in-app #29 (#4541): opened from a course drawer's 學習日誌 = this student's whole history, every status. Set before
// the watchers below are registered, so the first fetch already carries it.
const openedForStudent = Boolean(props.targetStudentId || String(props.targetStudentName || '').trim());
if (openedForStudent) {
  selectHistoryStudent(props.targetStudentId, props.targetStudentName);
  defaultWindowDisabled.value = true;
  reviewTab.value = 'all';
  teacherFilterTab.value = 'all';
  emit('clear-target-student'); // consumed once: a later plain visit to 學習日誌 must not keep this filter
}
// #4529 A: opened from 待補評量 (a student's course ids, whole history) or the dashboard's 看未填評量 (this campus,
// the card's window) = 未填 on every status, the same scope the entry point counted. Consumed once, like the student name.
if (unfilledTarget) {
  filters.start_date = unfilledTarget.startDate || '';
  filters.end_date = unfilledTarget.endDate || '';
  if (targetStudentClassIds.value.length) defaultWindowDisabled.value = true;
  reviewTab.value = 'all';
  emit('clear-target-student');
}
const replyMode = ref(false);
const feedbackReplyTextareaEl = ref(null);
const onlyUnfilled = ref(Boolean(unfilledTarget));
// #199: symmetric "only filled" lens so directors/super-admins can review completed
// assessments — every other filter here is unfilled/to-do oriented. Client-side display
// only (no API/data/permission change); mutually exclusive with onlyUnfilled below.
const onlyFilled = ref(false);
// 全部 / 未填 / 已填 三選一，仍由 onlyUnfilled / onlyFilled 兩個 ref 承載（持久化格式不變）。
const fillLensOptions = [
  { value: 'all', label: '全部' },
  { value: 'unfilled', label: '未填' },
  { value: 'filled', label: '已填' },
];
const fillLens = computed({
  get: () => (onlyUnfilled.value ? 'unfilled' : onlyFilled.value ? 'filled' : 'all'),
  set: (v) => { onlyUnfilled.value = v === 'unfilled'; onlyFilled.value = v === 'filled'; },
});
const showMoreFilters = ref(false);
// Advanced filter card (搜尋學生/篩選老師/日期範圍/科目) starts collapsed — it was
// permanently expanded, adding 4+ always-visible form rows above the record list on
// every load. Auto-expand only if a filter is already active on mount so context isn't hidden.
const showAdvancedFilters = ref(false);
const filterField = 'tw:h-11 tw:min-w-0 tw:text-tpl-body tw:md:text-tpl-body';
const filterDateField = 'tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:py-0 tw:leading-normal tw:text-foreground tw:tabular-nums tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const activeSecondaryFilterCount = computed(() => Number(isTeacher.value && teacherPriorityFilter.value !== 'all')
  + Number(feedbackFilter.value !== 'all'));
function selectTeacherReviewTab(tab) {
  teacherFilterTab.value = tab;
  teacherPriorityFilter.value = 'all';
}
function selectTeacherPriority(priority) {
  if (priority !== 'all') teacherFilterTab.value = 'all';
  teacherPriorityFilter.value = priority;
}
function toggleUnfilledShortcut() {
  if (isTeacher.value) {
    const on = teacherPriorityFilter.value === 'unfilled';
    selectTeacherPriority(on ? 'all' : 'unfilled');
    if (!on) showMoreFilters.value = true;
  } else {
    const on = onlyUnfilled.value;
    if (!on) reviewTab.value = 'all';
    onlyUnfilled.value = !on;
  }
}
watch(reviewTab, (t) => {
  if (!isDirectorRole.value) return;
  if (t === 'rejected' && onlyUnfilled.value) onlyUnfilled.value = false;
});
// #199: the two "only" lenses are mutually exclusive.
watch(onlyUnfilled, (v) => {
  if (v) onlyFilled.value = false;
  if (fillRateAttendance.value) fetchRecords();
});
watch(onlyFilled, (v) => { if (v) onlyUnfilled.value = false; });
// Bulk-approve is opt-in (Gmail/Files-style "Select" mode) rather than always-on
// checkboxes on every row/card — the checkbox only appears once the director
// explicitly enters selection mode, so single-record review (the common case)
// isn't cluttered with a selection affordance nobody asked for.
const selectionMode = ref(false);
const previewColspan = computed(() => (isTeacher.value ? 6 : 7) + (selectionMode.value ? 1 : 0));
function toggleSelectionMode() {
  selectionMode.value = !selectionMode.value;
}
function exitSelectionMode() {
  selectionMode.value = false;
}
const batchOperating = ref(false);
const draftAutoSaveKey = ref('');

const templatePhrases = {
  Progress: ['課本 p.XX ~ p.XX', '複習上次範圍', '練習題本 第X回'],
  NextHomework: ['課本 p.XX ~ p.XX', '題本 第X回', '背單字 Unit X'],
  NextWeekTestScope: ['課本 p.XX ~ p.XX', 'Unit X 單字', '第X章'],
  Comment: [
    '表現優良，繼續保持',
    '本次重點已有進步，可再多練習類似題型',
    '建議每日複習 15-30 分鐘，加深熟練度',
    '上課態度穩定，請持續維持',
    '課堂專注度可再提升，建議在家協助建立複習節奏',
    '若家長方便，可協助提醒孩子完成訂正與複習',
    '本次觀念理解穩定，建議持續用例題複習',
    '作業訂正請再留意計算與書寫細節',
    '考前可優先複習錯題與老師標記的重點',
    '鼓勵孩子上課多主動提問，有助於釐清觀念',
    '今日複習狀況良好，建議持續維持進度',
    '課堂問題問得很好，表示思考認真，請繼續保持',
    '本次課程偏複雜，建議週末再複習一次',
    '若作業遇到困難，可先跳過再回頭嘗試',
    '考前一週建議每天固定複習 20 分鐘',
    '本次測驗弱點已確認，下次課將針對性加強',
    '孩子學習態度積極，值得多給正向鼓勵',
    '建議每次上課前 5 分鐘快速翻閱上次筆記',
    '本次課程涵蓋考試重要範圍，需特別留意',
    '整體進度正常，預計下個月可完成本學期重點',
  ],
};

const COMMENT_PHRASE_PREVIEW_COUNT = 8;
const showAllCommentPhrases = ref(false);
const commentExtraCount = computed(() => Math.max(templatePhrases.Comment.length - COMMENT_PHRASE_PREVIEW_COUNT, 0));
const visibleCommentPhrases = computed(() => (
  showAllCommentPhrases.value
    ? templatePhrases.Comment
    : templatePhrases.Comment.slice(0, COMMENT_PHRASE_PREVIEW_COUNT)
));

const groupedRecordsByStudent = computed(() => {
  const groups = new Map();
  for (const record of records.value || []) {
    const studentId = Number(record?.student_id || 0) || null;
    const studentName = String(record?.student_name || '').trim() || '未命名學生';
    const key = studentId ? `student-${studentId}` : `name-${studentName}`;
    if (!groups.has(key)) {
      groups.set(key, {
        key,
        student_id: studentId,
        student_name: studentName,
        pending_count: 0,
        records: [],
      });
    }
    const group = groups.get(key);
    group.records.push(record);
    if (record?.Status === 'pending' || record?.Status === 'changes_requested') {
      group.pending_count += 1;
    }
  }

  const collator = new Intl.Collator('zh-Hant');
  return Array.from(groups.values())
    .map((group) => {
      group.records.sort((a, b) => {
        const aDate = String(a?.SessionDate || '');
        const bDate = String(b?.SessionDate || '');
        if (aDate !== bDate) return bDate.localeCompare(aDate);
        return String(b?.StartTime || '').localeCompare(String(a?.StartTime || ''));
      });
      return group;
    })
    .sort((a, b) => collator.compare(a.student_name, b.student_name));
});

const filteredRecords = computed(() => {
  let list = records.value || [];
  if (isTeacher.value) {
    if (teacherFilterTab.value === 'changes_requested') {
      list = list.filter(r => r.Status === 'changes_requested');
    } else if (teacherFilterTab.value === 'approved') {
      list = list.filter(r => r.Status === 'approved');
    } else if (teacherFilterTab.value === 'pending') {
      list = list.filter(r => r.Status === 'pending');
    }
    if (teacherPriorityFilter.value === 'unfilled') {
      list = list.filter(r =>
        (r.Status === 'pending' || r.Status === 'changes_requested') && !hasLearningRecordBody(r)
      );
    } else if (teacherPriorityFilter.value === 'changes_requested') {
      list = list.filter(r => r.Status === 'changes_requested');
    } else if (teacherPriorityFilter.value === 'overdue') {
      list = list.filter(isOverduePendingRecord);
    }
  } else if (isDirectorRole.value) {
    if (reviewTab.value === 'pending') {
      list = list.filter(r => r.Status === 'pending' || r.Status === 'changes_requested');
    } else if (reviewTab.value === 'changes_requested') {
      list = list.filter(r => r.Status === 'changes_requested');
    } else if (reviewTab.value === 'approved') {
      list = list.filter(r => r.Status === 'approved');
    } else if (reviewTab.value === 'rejected') {
      list = list.filter(r => r.Status === 'rejected');
    }
  }
  if (onlyUnfilled.value) {
    list = list.filter((r) => {
      if (hasLearningRecordBody(r)) return false;
      if (r.Status === 'pending' || r.Status === 'changes_requested') return true;
      if (r.Status === 'approved') {
        return reviewTab.value === 'approved' || reviewTab.value === 'all';
      }
      // #4529 A: a rejected record can be edited again, so an empty one is still to fill (the fill-rate card counts it).
      if (r.Status === 'rejected') return reviewTab.value === 'all';
      return false;
    });
  }
  // #199: "only filled" — records whose assessment body is written, for review.
  if (onlyFilled.value) {
    list = list.filter((r) => hasLearningRecordBody(r));
  }
  if (feedbackFilter.value === 'has') {
    list = list.filter(r => !!r.parent_feedback);
  } else if (feedbackFilter.value === 'unread') {
    list = list.filter((r) => parentFeedbackUnread(r) || recentlyReadFeedbackIds.value.has(Number(r?.id || 0)));
  }
  return list;
});

/**
 * 兩層分組：學生 → 科目子分組；並計算每位學生已載入評量的最舊/最新日期。
 * 科目排序：zh-Hant 字母排序；「未分類」永遠排最後。
 */
const filteredGroupedRecords = computed(() => {
  const subjectFilter = String(filters.subject || '').trim();
  const groups = new Map();
  const collator = new Intl.Collator('zh-Hant');
  // Memoize hasLearningRecordBody per record (stable for loaded records).
  const bodyCache = new WeakMap();
  const hasBody = (r) => {
    if (!r) return false;
    if (bodyCache.has(r)) return bodyCache.get(r);
    const v = hasLearningRecordBody(r);
    bodyCache.set(r, v);
    return v;
  };
  // 排序：需老師動作的（pending / changes_requested 且未填）置頂；
  // 已核准（含空白）依日期新→舊（修正 in-app 155 / GitHub 742，見 lib/learningRecordSort.js）。
  const sortRecords = (list) => {
    list.sort((a, b) => compareLearningRecords(a, b, hasBody));
    return list;
  };

  // Precompute per-(student,subject) status counts from raw records.value (ignores reviewTab).
  const rawCounts = new Map();
  for (const record of records.value || []) {
    if (subjectFilter && recordSubjectKey(record) !== subjectFilter) continue;
    const sid = Number(record?.student_id || 0) || null;
    const sname = String(record?.student_name || '').trim() || '未命名學生';
    const skey = sid ? `student-${sid}` : `name-${sname}`;
    const subj = recordSubjectKey(record);
    const ck = `${skey}::${subj}`;
    let c = rawCounts.get(ck);
    if (!c) {
      c = { approved: 0, pending: 0, changes_requested: 0, rejected: 0, unfilled: 0, total: 0 };
      rawCounts.set(ck, c);
    }
    c.total += 1;
    const s = record?.Status;
    if (s === 'approved') c.approved += 1;
    else if (s === 'rejected') c.rejected += 1;
    else if (s === 'changes_requested') c.changes_requested += 1;
    else if (s === 'pending') c.pending += 1;
    if (!hasBody(record) && (s === 'pending' || s === 'changes_requested' || s === 'approved' || s === 'rejected')) c.unfilled += 1;
  }

  for (const record of filteredRecords.value) {
    if (subjectFilter && recordSubjectKey(record) !== subjectFilter) continue;
    const studentId = Number(record?.student_id || 0) || null;
    const studentName = String(record?.student_name || '').trim() || '未命名學生';
    const key = studentId ? `student-${studentId}` : `name-${studentName}`;
    if (!groups.has(key)) {
      groups.set(key, {
        key,
        student_id: studentId,
        student_name: studentName,
        pending_count: 0,
        unfilled_body_count: 0,
        records: [],
        subjectMap: new Map(),
        oldest_date: '',
        newest_date: '',
      });
    }
    const group = groups.get(key);
    group.records.push(record);
    if (record?.Status === 'pending' || record?.Status === 'changes_requested') {
      group.pending_count += 1;
      if (!hasBody(record)) group.unfilled_body_count += 1;
    } else if (record?.Status === 'approved' && !hasBody(record)) {
      group.unfilled_body_count += 1;
    }
    const subjKey = recordSubjectKey(record);
    if (!group.subjectMap.has(subjKey)) group.subjectMap.set(subjKey, []);
    group.subjectMap.get(subjKey).push(record);
    const d = String(record?.SessionDate || '');
    if (d) {
      if (!group.oldest_date || d < group.oldest_date) group.oldest_date = d;
      if (!group.newest_date || d > group.newest_date) group.newest_date = d;
    }
  }

  return Array.from(groups.values())
    .map(group => {
      const subjectGroups = Array.from(group.subjectMap.entries())
        .map(([subject, list]) => {
          const counts = rawCounts.get(`${group.key}::${subject}`) || null;
          let shown = 0;
          if (counts) {
            if (isStatusInCurrentTab('approved')) shown += counts.approved;
            if (isStatusInCurrentTab('pending')) shown += counts.pending;
            if (isStatusInCurrentTab('changes_requested')) shown += counts.changes_requested;
            if (isStatusInCurrentTab('rejected')) shown += counts.rejected;
          }
          const hiddenCount = counts ? Math.max(0, counts.total - shown) : 0;
          return {
            subject,
            count: list.length,
            records: sortRecords(list.slice()),
            statusCounts: counts,
            hiddenCount,
          };
        })
        .sort((a, b) => {
          if (a.subject === '未分類' && b.subject !== '未分類') return 1;
          if (b.subject === '未分類' && a.subject !== '未分類') return -1;
          return collator.compare(a.subject, b.subject);
        });
      group.subjectGroups = subjectGroups;
      group.records = sortRecords(group.records.slice());
      delete group.subjectMap;
      return group;
    })
    .sort((a, b) => collator.compare(a.student_name, b.student_name));
});

// 學生卡片展開/收合狀態：獨立於 filteredGroupedRecords 之外記錄，只在「第一次
// 看到這個學生」時套用預設展開，之後完全跟隨老師手動點擊。避免 in-app bug：
// 每次送出評量、輪詢更新導致 filteredGroupedRecords 重新計算，若展開狀態直接
// 綁定 groupIndex === 0，Vue 會在每次重繪時把第一位學生的卡片強制重新展開，
// 蓋掉老師剛收合的動作。
const openGroupKeys = ref(new Set());
const seenGroupKeys = new Set();
watch(filteredGroupedRecords, (groups) => {
  (groups || []).forEach((g, i) => {
    if (seenGroupKeys.has(g.key)) return;
    seenGroupKeys.add(g.key);
    if (i === 0 || groups.length === 1) openGroupKeys.value.add(g.key);
  });
}, { immediate: true });
function setGroupOpen(key, open) {
  if (open) openGroupKeys.value.add(key);
  else openGroupKeys.value.delete(key);
}

const pendingCount = computed(() => (records.value || []).filter(r => r.Status === 'pending' || r.Status === 'changes_requested').length);
const kpiPendingOnlyCount = computed(() => (records.value || []).filter(r => r.Status === 'pending').length);
const changesRequestedCount = computed(() => (records.value || []).filter(r => r.Status === 'changes_requested').length);
const approvedCount = computed(() => (records.value || []).filter(r => r.Status === 'approved').length);
const rejectedCount = computed(() => (records.value || []).filter(r => r.Status === 'rejected').length);

// 主任審核分頁 badge 的權威來源：伺服器端全量 per-status 計數（#139/#595）。
// 列表分頁只載一頁，client 計數會與總覽（server 全量）對不起來；badge 改用 server 計數，
// 載入前以 client 計數 fallback，避免閃爍。
const serverStatusCounts = ref(null);
const serverPendingBadge = computed(() => {
  if (!serverStatusCounts.value) return kpiPendingOnlyCount.value;
  return Number(serverStatusCounts.value.pending || 0);
});
const serverChangesBadge = computed(() => {
  if (!serverStatusCounts.value) return changesRequestedCount.value;
  return Number(serverStatusCounts.value.changes_requested || 0);
});
const serverApprovedBadge = computed(() => {
  if (!serverStatusCounts.value) return approvedCount.value;
  return Number(serverStatusCounts.value.approved || 0);
});
const kpiUnfilledCount = computed(() =>
  (records.value || []).filter((r) => {
    if (hasLearningRecordBody(r)) return false;
    return r.Status === 'pending' || r.Status === 'changes_requested' || r.Status === 'approved' || r.Status === 'rejected';
  }).length
);
const directorReviewHint = computed(() => ({
  pending: '確認內容後核准；空白評量先請老師補填。',
  changes_requested: '依主任意見追蹤老師修改，完成後會回到待主任核准。',
  approved: '這裡只供查閱已完成審核的評量。',
  rejected: '這裡查看已退回紀錄，必要時再開啟處理。',
  all: '跨狀態查閱全部評量。',
}[reviewTab.value] || ''));
const parentFeedbackUnread = (record) => {
  const fb = record?.parent_feedback;
  return isTeacher.value ? !!fb?.unread_for_teacher : !!fb?.unread_for_director;
};
const teacherCommentUnread = (record) => {
  const comment = record?.teacher_comment;
  return isTeacher.value ? !!comment?.unread_for_teacher : false;
};
const markParentFeedbackRead = async (record) => {
  const feedback = record?.parent_feedback;
  if (!feedback?.id || !parentFeedbackUnread(record)) return;
  try {
    const token = await getToken();
    if (!token) throw new Error('missing auth token');
    const res = await fetch(`/api/v1/learning-record-feedbacks/${feedback.id}/read`, {
      method: 'POST',
      headers: { 'Authorization': `Bearer ${token}` },
    });
    if (!res.ok) throw new Error(`mark read failed: ${res.status}`);
    if (feedbackFilter.value === 'unread') {
      const id = Number(record?.id || 0);
      if (id > 0) {
        recentlyReadFeedbackIds.value.add(id);
        recentlyReadFeedbackIds.value = new Set(recentlyReadFeedbackIds.value);
      }
    }
    if (isTeacher.value) feedback.unread_for_teacher = false;
    else feedback.unread_for_director = false;
    emit('feedback-read');
  } catch (e) {
    console.warn('[LR] Failed to mark parent feedback as read');
  }
};
const updateRecordTeacherComment = (recordId, comment) => {
  const rid = Number(recordId || 0);
  if (!rid) return;
  const apply = (record) => (Number(record?.id || 0) === rid ? { ...record, teacher_comment: comment } : record);
  records.value = (records.value || []).map(apply);
  if (_activeRecordRef.value && Number(_activeRecordRef.value.id || 0) === rid) {
    _activeRecordRef.value = { ..._activeRecordRef.value, teacher_comment: comment };
  }
};
const markTeacherCommentRead = async (record) => {
  const comment = record?.teacher_comment;
  if (!comment?.id || !teacherCommentUnread(record)) return;
  try {
    const token = await getToken();
    if (!token) throw new Error('missing auth token');
    const res = await fetch(`/api/v1/learning-record-teacher-comments/${comment.id}/read`, {
      method: 'POST',
      headers: { 'Authorization': `Bearer ${token}` },
    });
    if (!res.ok) throw new Error(`mark read failed: ${res.status}`);
    updateRecordTeacherComment(record.id, { ...comment, unread_for_teacher: false });
  } catch (e) {
    console.warn('[LR] Failed to mark teacher comment as read');
  }
};
const saveTeacherComment = async () => {
  const recordId = Number(_activeRecordRef.value?.id || form.id || 0);
  if (!recordId || teacherCommentSaving.value) return;
  const content = String(teacherCommentContent.value || '').trim();
  if (!content || content.length > 500) {
    teacherCommentError.value = '主任評語需為 1-500 字';
    return;
  }
  teacherCommentSaving.value = true;
  teacherCommentError.value = '';
  try {
    const token = await getToken();
    if (!token) throw new Error('請重新登入');
    const res = await fetch(`/api/v1/learning-records/${recordId}/teacher-comment`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        'Authorization': `Bearer ${token}`,
      },
      body: JSON.stringify({ content }),
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(json?.message || '儲存主任評語失敗');
    updateRecordTeacherComment(recordId, json.comment || null);
    teacherCommentContent.value = json.comment?.content || content;
  } catch (e) {
    teacherCommentError.value = e?.message || '儲存主任評語失敗';
  } finally {
    teacherCommentSaving.value = false;
  }
};

// 老師/主任回覆家長（家長可見）；送出後重新取得回覆串並同步清單。
const submitFeedbackReply = async () => {
  const fb = _activeRecordRef.value?.parent_feedback;
  if (!fb?.id || feedbackReplySaving.value) return;
  const content = String(feedbackReplyDraft.value || '').trim();
  if (!content || content.length > 1000) {
    feedbackReplyError.value = '回覆需為 1-1000 字';
    return;
  }
  feedbackReplySaving.value = true;
  feedbackReplyError.value = '';
  try {
    const token = await getToken();
    if (!token) throw new Error('請重新登入');
    const res = await fetch(`/api/v1/learning-record-feedbacks/${fb.id}/reply`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({ content }),
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(json?.message || '回覆失敗');
    const repRes = await fetch(`/api/v1/learning-record-feedbacks/${fb.id}/replies`, {
      headers: { 'Authorization': `Bearer ${token}` },
    });
    const repJson = await repRes.json().catch(() => ({}));
    const replies = repJson?.data || [];
    const newFb = { ...fb, replies };
    const rid = Number(_activeRecordRef.value?.id || 0);
    _activeRecordRef.value = { ..._activeRecordRef.value, parent_feedback: newFb };
    records.value = (records.value || []).map(r => Number(r?.id || 0) === rid ? { ...r, parent_feedback: newFb } : r);
    feedbackReplyDraft.value = '';
    emit('feedback-read');
    if (pageMode.value === 'parent_messages' && feedbackFilter.value === 'awaiting_reply') {
      await fetchRecords();
    }
  } catch (e) {
    feedbackReplyError.value = e?.message || '回覆失敗';
  } finally {
    feedbackReplySaving.value = false;
  }
};

const dismissFeedbackAwaiting = async () => {
  const fb = _activeRecordRef.value?.parent_feedback;
  if (!fb?.id || feedbackDismissSaving.value || feedbackReplySaving.value) return;
  feedbackDismissSaving.value = true;
  feedbackReplyError.value = '';
  try {
    const token = await getToken();
    if (!token) throw new Error('請重新登入');
    const res = await fetch(`/api/v1/learning-record-feedbacks/${fb.id}/dismiss-awaiting`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(json?.message || '標記失敗');
    const rid = Number(_activeRecordRef.value?.id || 0);
    const newFb = { ...fb, awaiting_staff_reply: false };
    _activeRecordRef.value = { ..._activeRecordRef.value, parent_feedback: newFb };
    records.value = (records.value || []).map(r => Number(r?.id || 0) === rid ? { ...r, parent_feedback: newFb } : r);
    emit('feedback-read');
    if (pageMode.value === 'parent_messages' && feedbackFilter.value === 'awaiting_reply') {
      await fetchRecords();
    }
  } catch (e) {
    feedbackReplyError.value = e?.message || '標記失敗';
  } finally {
    feedbackDismissSaving.value = false;
  }
};

const parentFeedbackCount = computed(() => (records.value || []).filter(r => !!r.parent_feedback).length);
const unreadParentFeedbackCount = computed(() => (records.value || []).filter(parentFeedbackUnread).length);

/**
 * 目前頂部 tab（reviewTab / teacherFilterTab）隱藏了幾筆「否則會顯示」的記錄。
 * 當此值 > 0 時，在畫面上方顯示 info banner，提示使用者資料未遺失。
 * 參考：GitHub Issues / Notion filter banner、Nielsen "Visibility of system status"。
 */
const hiddenByTabCount = computed(() => {
  const all = records.value || [];
  if (isTeacher.value) {
    if (teacherFilterTab.value === 'changes_requested') {
      return all.length - all.filter(r => r.Status === 'changes_requested').length;
    }
    if (teacherFilterTab.value === 'approved') {
      return all.length - all.filter(r => r.Status === 'approved').length;
    }
    if (teacherFilterTab.value === 'pending') {
      return all.length - all.filter(r => r.Status === 'pending').length;
    }
    return 0;
  }
  if (isDirectorRole.value) {
    if (reviewTab.value === 'pending') {
      return all.length - all.filter(r => r.Status === 'pending').length;
    }
    if (reviewTab.value === 'changes_requested') {
      return all.length - all.filter(r => r.Status === 'changes_requested').length;
    }
    if (reviewTab.value === 'approved') {
      return all.length - all.filter(r => r.Status === 'approved').length;
    }
    if (reviewTab.value === 'rejected') {
      return all.length - all.filter(r => r.Status === 'rejected').length;
    }
    return 0;
  }
  return 0;
});

/** 目前 tab 的人類可讀名稱，用於 banner 文案。 */
const currentTabLabel = computed(() => {
  if (isTeacher.value) {
    return ({
      pending: '待審核',
      changes_requested: '需修改',
      approved: '已核准',
    })[teacherFilterTab.value] || '';
  }
  if (isDirectorRole.value) {
    return ({
      pending: '待主任核准',
      changes_requested: '老師需修改',
      approved: '已核准',
      rejected: '已退回',
    })[reviewTab.value] || '';
  }
  return '';
});

/**
 * 判斷某個 status 是否落在目前 tab 的顯示範圍內。
 * 回傳 true 代表該 status 的記錄不會被 tab 隱藏。
 */
const isStatusInCurrentTab = (status) => {
  if (isTeacher.value) {
    const t = teacherFilterTab.value;
    if (t === 'all') return true;
    return t === status;
  }
  if (isDirectorRole.value) {
    const t = reviewTab.value;
    if (t === 'all') return true;
    if (t === 'pending') return status === 'pending';
    return t === status;
  }
  return true;
};

function selectHistoryStudent(rawId, name) {
  const id = Number(rawId);
  if (!Number.isSafeInteger(id) || id <= 0) {
    filters.student_name = String(name || '').trim();
    return;
  }
  historyStudent.value = { id, name: String(name || '').trim() || '這位學生',
    preview: showContentPreview.value, windowDisabled: defaultWindowDisabled.value };
  filters.student_name = '';
  showContentPreview.value = true;
  // A failed refresh must not leave other learners under the selected name.
  records.value = records.value.filter(r => Number(r.student_id) === id);
  recordsPagination.value = { currentPage: 1, lastPage: 1, total: records.value.length, loading: false };
}

function filterByStudent(group) {
  if (!group.student_id || historyStudent.value?.id === group.student_id) return;
  const previousWindow = resolvedDefaultWindowStart.value;
  setGroupOpen(group.key, true);
  selectHistoryStudent(group.student_id, group.student_name);
  defaultWindowDisabled.value = true;
  if (previousWindow === resolvedDefaultWindowStart.value) fetchRecords();
}

function clearHistoryStudent(refresh = false) {
  if (!historyStudent.value) return;
  const previousWindow = resolvedDefaultWindowStart.value;
  showContentPreview.value = historyStudent.value.preview;
  defaultWindowDisabled.value = historyStudent.value.windowDisabled;
  historyStudent.value = null;
  if (refresh && previousWindow === resolvedDefaultWindowStart.value) fetchRecords();
}

function applyRecordFilters() {
  if (filters.student_name.trim()) clearHistoryStudent();
  fetchRecords();
}

/** 一鍵切回「全部」tab，供 banner CTA 使用。 */
const showAllStatuses = () => {
  if (isTeacher.value) {
    teacherFilterTab.value = 'all';
  } else if (isDirectorRole.value) {
    reviewTab.value = 'all';
  }
};

// Batch scope = rows on screen (subject filter included) in a reviewable tab while selecting;
// leaving selection mode or the tab drops the selection.
const selection = useSelection(computed(() => filteredGroupedRecords.value.flatMap((g) => g.records)), {
  canSelect: (r) => selectionMode.value && isDirectorRole.value
    && (reviewTab.value === 'pending' || reviewTab.value === 'changes_requested')
    && (r.Status === 'pending' || r.Status === 'changes_requested'),
});
const selectAllState = computed(() => selection.all ? true : selection.mixed ? 'indeterminate' : false);

// While in selection mode, tapping the row/card toggles its checkbox instead of
// opening the detail modal — matches the mode's own affordance (Gmail/Files pattern).
const handleRecordCardClick = (record) => {
  const selectable = record?.Status === 'pending' || record?.Status === 'changes_requested';
  if (selectionMode.value && selectable) {
    selection.toggle(record.id);
    return;
  }
  viewRecord(record);
};

// Teacher schedule state
const scheduleView = ref('today');
const weekOffset = ref(0);  // 0 = current week, -1 = last week, +1 = next week

// Bulk backfill state
const showBulkModal = ref(false);
const bulkForm = reactive({ studentId: '', courseId: '' });
const bulkCourseOptions = ref([]);
const bulkDateList = ref([]);
const bulkSelectedDates = ref([]);
const bulkExistingDates = ref([]);
const bulkDatesLoading = ref(false);
const bulkSubmitting = ref(false);

const subjectList = ref([]);


const form = reactive({
  id: null,
  StudentID: '',
  TeacherID: '',
  ClassSessionID: 0,
  Subject: '數學',
  SessionDate: localTodayYmd(),
  StartTime: '18:00',
  EndTime: '20:00',
  HomeworkStatus: 'completed',
  QuizScore: '',
  Progress: '',
  NextHomework: '',
  NextWeekTestScope: '',
  Performance: 'good',
  Comment: '',
  StuckPoints: '',
  Remedy: '',
  NextCheck: '',
  CheckResult: '',
  CheckOfRecordID: null,
  CheckText: '',
  Status: '',
  ReviewNote: ''
});

const forceReadOnly = ref(false);
const _activeRecordRef = ref(null);
const previousLessonSummary = ref(null);
const previousSummaryLoading = ref(false);
const previousSummaryError = ref('');
const previousSummaryContext = ref({ studentClassId: 0, sessionDate: '', excludeId: 0, startTime: '' });
// TrueFit V1 (#4970): the previous lesson's 下次要驗收什麼, graded here into CheckResult.
const previousCheck = ref(null);
const CHECK_RESULT_OPTIONS = [
  { value: 'independent', label: '獨立完成' },
  { value: 'hinted', label: '需要提示' },
  { value: 'not_yet', label: '還不會' },
];
const formatMonthDay = (ymd) => String(ymd || '').slice(5, 10).replace('-', '/');
// 還不會: carry the same check into this lesson unless the teacher already wrote a new one.
// #6094: the result belongs to the check it was picked for; a draft keeps the pair, and a different check asks again.
const onCheckResultPicked = (value) => {
  // Update the source and result in one native handler before the stale-check watcher runs.
  form.CheckOfRecordID = previousCheck.value?.id ?? null;
  form.CheckText = previousCheck.value?.next_check || '';
  form.CheckResult = value;
  if (value === 'not_yet' && !String(form.NextCheck || '').trim() && previousCheck.value?.next_check) {
    form.NextCheck = carriedNextCheck = previousCheck.value.next_check;
  }
};
// A check copied by 還不會 belongs to that lesson: another lesson drops the card at once, and the copy unless edited since.
let carriedNextCheck = '';
const dropPreviousCheckCard = () => {
  previousCheck.value = null;
  if (carriedNextCheck && form.NextCheck === carriedNextCheck) form.NextCheck = '';
  carriedNextCheck = '';
};
const clearCheckResult = () => { form.CheckResult = ''; form.CheckOfRecordID = null; form.CheckText = ''; };
// A restored draft or saved record whose result graded another check than the one now shown: clear it to grade again.
// A result stays only while the card shows the same check (record and text) it graded; a saved record learns its text here.
watch(() => [previousCheck.value?.id, previousCheck.value?.next_check, form.CheckResult, form.CheckOfRecordID, form.CheckText], ([shownId, shownText, result, gradedId, gradedText]) => {
  if (!shownId || !result) return;
  if (Number(gradedId || 0) !== Number(shownId) || (gradedText && gradedText !== shownText)) clearCheckResult();
  else if (!gradedText) form.CheckText = shownText || '';
});
const teacherCommentContent = ref('');
const teacherCommentSaving = ref(false);
const teacherCommentError = ref('');
const feedbackReplyDraft = ref('');
const feedbackReplySaving = ref(false);
const feedbackDismissSaving = ref(false);
const feedbackReplyError = ref('');

/** 主任從列表／卡片直接開「給老師評語」，不必先進完整編輯 */
const AUTHOR_SNAPSHOT_FIELDS = [
  ['Progress', '進度'], ['NextHomework', '作業'], ['NextWeekTestScope', '下週考試範圍'], ['QuizScore', '測驗成績'],
  ['HomeworkStatus', '作業完成度'], ['Performance', '課堂表現'], ['Comment', '備註'],
  ['StuckPoints', '卡在哪裡'], ['Remedy', '補強方法'], ['NextCheck', '下次驗收'],
];
const safeAttachmentHref = safeHttpHref;
const showAuthorSnapshots = ref(false);
const authorSnapshots = ref([]);
const authorSnapshotsBusy = ref(false);
const authorSnapshotsError = ref('');
let authorSnapshotsTrigger = null;
let authorSnapshotsRequest = null;

const openAuthorSnapshots = (event) => {
  if (!isDirectorRole.value || !form.id) return;
  authorSnapshotsTrigger = event.currentTarget;
  showAuthorSnapshots.value = true;
  loadAuthorSnapshots();
};

const loadAuthorSnapshots = async () => {
  if (!isDirectorRole.value || !showAuthorSnapshots.value || !form.id || authorSnapshotsBusy.value) return;
  const recordId = form.id;
  const controller = new AbortController();
  authorSnapshotsRequest = controller;
  authorSnapshots.value = [];
  authorSnapshotsBusy.value = true;
  authorSnapshotsError.value = '';
  try {
    const token = await getToken();
    if (controller.signal.aborted) return;
    if (!token) {
      authorSnapshotsError.value = '請重新登入後再開啟原作者內容。';
      return;
    }
    const res = await fetch(`/api/v1/learning-records/${recordId}/author-snapshots`, {
      headers: { Authorization: `Bearer ${token}` },
      signal: controller.signal,
    });
    if (!res.ok) throw new Error('Failed to load author snapshots');
    const snapshots = await res.json();
    if (!controller.signal.aborted && form.id === recordId) authorSnapshots.value = snapshots;
  } catch {
    if (!controller.signal.aborted && form.id === recordId) {
      authorSnapshotsError.value = '原作者內容載入失敗，請重新載入。';
    }
  } finally {
    if (authorSnapshotsRequest === controller) {
      authorSnapshotsBusy.value = false;
      authorSnapshotsRequest = null;
    }
  }
};

const closeAuthorSnapshots = () => {
  authorSnapshotsRequest?.abort();
  authorSnapshotsRequest = null;
  authorSnapshots.value = [];
  authorSnapshotsBusy.value = false;
  authorSnapshotsError.value = '';
  showAuthorSnapshots.value = false;
};

const focusAuthorSnapshotsTrigger = (event) => {
  event.preventDefault();
  if (showModal.value && authorSnapshotsTrigger?.isConnected) authorSnapshotsTrigger.focus();
  authorSnapshotsTrigger = null;
};

const showDirectorNoteModal = ref(false);
const directorNoteTarget = ref(null);
const directorNoteDraft = ref('');
const directorNoteSaving = ref(false);
const directorNoteError = ref('');
let directorNoteTrigger = null;

const openDirectorNoteModal = (record, event) => {
  if (!isDirectorRole.value || !record?.id) return;
  directorNoteTrigger = event.currentTarget;
  directorNoteTarget.value = record;
  directorNoteDraft.value = String(record?.teacher_comment?.content || '').trim() || '';
  directorNoteError.value = '';
  showDirectorNoteModal.value = true;
};

const closeDirectorNoteModal = () => {
  showDirectorNoteModal.value = false;
  directorNoteTarget.value = null;
  directorNoteDraft.value = '';
  directorNoteError.value = '';
  directorNoteSaving.value = false;
};

const requestDirectorNoteClose = (open) => {
  if (!open && !directorNoteSaving.value) closeDirectorNoteModal();
};

const focusDirectorNoteTrigger = (event) => {
  event.preventDefault();
  if (directorNoteTrigger?.isConnected) directorNoteTrigger.focus();
  directorNoteTrigger = null;
};

const submitDirectorNoteModal = async () => {
  const recordId = Number(directorNoteTarget.value?.id || 0);
  if (!recordId || directorNoteSaving.value) return;
  const content = String(directorNoteDraft.value || '').trim();
  if (!content || content.length > 500) {
    directorNoteError.value = '主任評語需為 1-500 字';
    return;
  }
  directorNoteSaving.value = true;
  directorNoteError.value = '';
  const savedOwnerEpoch = ownerEpoch.value;
  try {
    const token = await getToken();
    if (savedOwnerEpoch !== ownerEpoch.value) return;
    if (!token) throw new Error('請重新登入');
    const res = await fetch(`/api/v1/learning-records/${recordId}/teacher-comment`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        'Authorization': `Bearer ${token}`,
      },
      body: JSON.stringify({ content }),
    });
    const json = await res.json().catch(() => ({}));
    if (savedOwnerEpoch !== ownerEpoch.value) return;
    if (!res.ok) throw new Error(json?.message || '儲存主任評語失敗');
    updateRecordTeacherComment(recordId, json.comment || null);
    if (Number(form.id) === recordId) {
      teacherCommentContent.value = json.comment?.content || content;
    }
    closeDirectorNoteModal();
  } catch (e) {
    if (savedOwnerEpoch === ownerEpoch.value) directorNoteError.value = e?.message || '儲存主任評語失敗';
  } finally {
    if (savedOwnerEpoch === ownerEpoch.value) directorNoteSaving.value = false;
  }
};
const teacherChangeForm = reactive({
  record_id: null,
  teacher_id: '',
  reason: '',
  student_name: '',
  current_teacher_name: '',
  session_date: '',
  update_class: false,
});

const isSessionStarted = (sessionDate, startTime) => {
  const date = String(sessionDate || '').slice(0, 10);
  const time = normalizeTime(startTime);
  if (!date) return true;
  if (!time) {
    const dayStart = new Date(`${date}T00:00:00`);
    if (Number.isNaN(dayStart.getTime())) return true;
    return Date.now() >= dayStart.getTime();
  }
  const startAt = new Date(`${date}T${time}:00`);
  if (Number.isNaN(startAt.getTime())) return true;
  return Date.now() >= startAt.getTime();
};

const resolveTimeLockMessage = (sessionDate, startTime) => (
  isSessionStarted(sessionDate, startTime) ? '' : '上課開始後開放填寫'
);

const timeLockMessage = computed(() => resolveTimeLockMessage(form.SessionDate, form.StartTime));
/** 上課日期：有綁定堂次時鎖定；主任僅依範本帶入時間時仍可改日期以重算。 */
const isSessionDateLocked = computed(() => isTeacher.value || Number(form.ClassSessionID || 0) > 0);
/** 開始／結束時間：老師一律鎖定；有 ClassSessionID 或主任已成功帶入課程時間則鎖定。 */
const isSessionTimeLocked = computed(() => {
  if (isTeacher.value) return true;
  if (Number(form.ClassSessionID || 0) > 0) return true;
  if (isDirectorRole.value && formTimesFromBinding.value) return true;
  return false;
});

const isReadOnly = computed(() => {
  if (forceReadOnly.value) return true;
  if (timeLockMessage.value) return true;
  if (form.Status === 'approved') {
    if (isDirectorRole.value) return false;
    return true;
  }
  return false;
});

const teacherOptions = computed(() =>
  (Array.isArray(teacherList.value) ? teacherList.value : []).map(t => ({ value: t.id, label: t.username || t.T_Name || t.Name || '?' }))
);
const teacherFilterNames = computed(() =>
  [...new Set(teacherOptions.value.map((option) => option.label).filter((name) => name !== '?'))]
    .sort((a, b) => a.localeCompare(b, 'zh-Hant'))
);

const studentOptions = computed(() =>
  (Array.isArray(studentList.value) ? studentList.value : []).map(s => {
    const contact = s.phone || s.parent_phone || '';
    return {
      value: s.id,
      label: contact ? `${s.name} (${contact})` : s.name
    };
  })
);

const currentStudentName = computed(() => {
  const studentId = String(form.StudentID || '');
  if (!studentId) return '未綁定堂次';
  const fromList = studentList.value.find((item) => String(item.id) === studentId)?.name;
  if (fromList) return fromList;
  const fromRecord = _activeRecordRef.value?.student_name;
  if (fromRecord) return fromRecord;
  return `學生 #${studentId}`;
});

const currentTeacherName = computed(() => {
  const teacherId = String(form.TeacherID || props.userId || '');
  if (!teacherId) return '未指派老師';
  const matched = teacherList.value.find((item) => String(item.id) === teacherId);
  return matched?.username || matched?.T_Name || matched?.Name || `老師 #${teacherId}`;
});

const bulkStudentOptions = computed(() => {
  const students = Array.isArray(studentList.value) ? studentList.value : [];
  const courses = Array.isArray(courseList.value) ? courseList.value : [];
  const courseStudentIds = new Set(courses.map(c => String(c.student_id)).filter(Boolean));
  const withCourses = courseStudentIds.size > 0
    ? students.filter(s => courseStudentIds.has(String(s.id)))
    : students;

  // Deduplicate exact same id first.
  const byId = new Map();
  for (const s of withCourses) {
    byId.set(String(s.id), s);
  }
  const dedupById = Array.from(byId.values());

  // If same name appears twice and only one has contact, keep the one with contact.
  const groups = new Map();
  for (const s of dedupById) {
    const key = String(s.name || '').trim();
    if (!key) continue;
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(s);
  }

  const keptIds = new Set();
  for (const group of groups.values()) {
    if (group.length <= 1) {
      keptIds.add(String(group[0].id));
      continue;
    }
    const withContact = group.filter(s => Boolean((s.phone || s.parent_phone || '').trim()));
    const withoutContact = group.filter(s => !Boolean((s.phone || s.parent_phone || '').trim()));
    if (withContact.length === 1 && withoutContact.length >= 1) {
      keptIds.add(String(withContact[0].id));
    } else {
      group.forEach(s => keptIds.add(String(s.id)));
    }
  }

  return dedupById
    .filter(s => keptIds.has(String(s.id)))
    .map(s => {
      const contact = s.phone || s.parent_phone || '';
      return {
        value: s.id,
        label: contact ? `${s.name} (${contact})` : s.name
      };
    });
});

const upsertRecordInList = (incoming) => {
  if (!incoming || !incoming.id) return;
  if (historyStudent.value && Number(incoming.student_id || incoming.StudentID) !== historyStudent.value.id) return;
  const effTidForName = incoming.effective_teacher_id ?? incoming.TeacherID ?? incoming.teacher_id;
  const normalized = {
    ...incoming,
    id: Number(incoming.id),
    student_id: Number(incoming.student_id || incoming.StudentID || 0) || null,
    student_name: incoming.student_name || studentList.value.find((s) => String(s.id) === String(incoming.student_id || incoming.StudentID || ''))?.name || '',
    teacher_name: incoming.teacher_name || teacherList.value.find((t) => String(t.id) === String(effTidForName || ''))?.Name || '',
    student_class_label: incoming.student_class_label || incoming.Subject || '',
  };
  const next = [...records.value];
  const idx = next.findIndex((record) => Number(record?.id || 0) === normalized.id);
  if (idx >= 0) {
    next[idx] = { ...next[idx], ...normalized };
  } else {
    next.unshift(normalized);
  }
  records.value = next;
};

const buildLocalRecordFromForm = (savedRecord = null) => {
  const studentId = Number(form.StudentID || savedRecord?.student_id || savedRecord?.StudentID || 0) || null;
  const teacherId = Number(form.TeacherID || savedRecord?.TeacherID || savedRecord?.teacher_id || 0) || null;
  const student = studentList.value.find((item) => String(item.id) === String(studentId || ''));
  const teacher = teacherList.value.find((item) => String(item.id) === String(teacherId || ''));
  return {
    ...(savedRecord || {}),
    id: Number(savedRecord?.id || form.id || 0),
    StudentID: studentId,
    student_id: studentId,
    TeacherID: teacherId,
    teacher_id: teacherId,
    ClassSessionID: Number(form.ClassSessionID || savedRecord?.ClassSessionID || 0) || 0,
    Subject: form.Subject || savedRecord?.Subject || '',
    SessionDate: form.SessionDate || savedRecord?.SessionDate || '',
    StartTime: form.StartTime || savedRecord?.StartTime || '',
    EndTime: form.EndTime || savedRecord?.EndTime || '',
    HomeworkStatus: form.HomeworkStatus ?? savedRecord?.HomeworkStatus ?? null,
    QuizScore: form.QuizScore ?? savedRecord?.QuizScore ?? '',
    Progress: form.Progress ?? savedRecord?.Progress ?? '',
    NextHomework: form.NextHomework ?? savedRecord?.NextHomework ?? '',
    NextWeekTestScope: form.NextWeekTestScope ?? savedRecord?.NextWeekTestScope ?? '',
    Performance: form.Performance ?? savedRecord?.Performance ?? '',
    Comment: form.Comment ?? savedRecord?.Comment ?? '',
    Status: savedRecord?.Status || form.Status || 'pending',
    ReviewNote: savedRecord?.ReviewNote ?? form.ReviewNote ?? '',
    student_name: savedRecord?.student_name || student?.name || '',
    teacher_name: savedRecord?.teacher_name || teacher?.username || teacher?.T_Name || teacher?.Name || '',
    student_class_label: savedRecord?.student_class_label || savedRecord?.Subject || form.Subject || '',
  };
};

// ── Auth ──
const getToken = async () => {
  const { data: { session } } = await supabase.auth.getSession();
  return session?.access_token;
};

const homeworkStatusLabel = (status) => {
  const map = {
    completed: '已完成',
    partial: '部分完成',
    incomplete: '未完成',
    missing: '未攜帶',
  };
  return map[String(status || '').trim()] || '—';
};

// #6094: a newer load or a reset supersedes any in-flight summary request (its late answer is dropped).
let previousSummaryRequest = 0;
const resetPreviousSummaryState = () => {
  previousSummaryRequest += 1;
  previousLessonSummary.value = null;
  previousCheck.value = null;
  previousSummaryError.value = '';
  previousSummaryLoading.value = false;
  previousSummaryContext.value = { studentClassId: 0, sessionDate: '', excludeId: 0, startTime: '' };
  carriedNextCheck = '';
};

const loadLatestApprovedSummary = async ({ studentClassId = 0, sessionDate = '', excludeId = 0 } = {}) => {
  const requestId = ++previousSummaryRequest;
  const isLatest = () => requestId === previousSummaryRequest;
  const sid = Number(studentClassId || 0);
  if (sid <= 0) {
    previousLessonSummary.value = null;
    previousCheck.value = null;
    previousSummaryError.value = '';
    previousSummaryLoading.value = false;
    return;
  }

  // #6094: an earlier lesson on the same day counts as the previous one, as the save check allows.
  const startTime = normalizeTime(form.StartTime) || String(form.StartTime || '').slice(0, 5);
  previousSummaryContext.value = {
    studentClassId: sid,
    sessionDate: String(sessionDate || '').slice(0, 10),
    excludeId: Number(excludeId || 0),
    startTime: /^\d{1,2}:\d{2}/.test(startTime) ? startTime : '',
  };
  previousSummaryLoading.value = true;
  previousSummaryError.value = '';
  dropPreviousCheckCard(); // only a response for the current lesson can be graded or copied

  try {
    const token = await getToken();
    if (!token) throw new Error('請重新登入');
    const params = new URLSearchParams({ student_class_id: String(sid) });
    if (previousSummaryContext.value.sessionDate) params.set('session_date', previousSummaryContext.value.sessionDate);
    if (previousSummaryContext.value.excludeId > 0) params.set('exclude_id', String(previousSummaryContext.value.excludeId));
    if (previousSummaryContext.value.startTime) params.set('start_time', previousSummaryContext.value.startTime);
    const res = await fetch(`/api/v1/learning-records/latest-approved-summary?${params.toString()}`, {
      headers: { Authorization: `Bearer ${token}` },
    });
    const json = await res.json().catch(() => ({}));
    if (!isLatest()) return;
    if (!res.ok) throw new Error(json?.message || '上一堂資料載入失敗');
    previousLessonSummary.value = json?.summary || null;
    previousCheck.value = json?.previous_check || null;
  } catch (e) {
    if (!isLatest()) return;
    console.error('[LR] load latest-approved-summary failed:', e);
    previousLessonSummary.value = null;
    previousCheck.value = null;
    previousSummaryError.value = '上一堂資料暫時無法讀取，請稍後再試';
  } finally {
    if (isLatest()) previousSummaryLoading.value = false;
  }
};

// ── Fetch dropdown data ──
const fetchTeachers = async () => {
  const requestedOwnerEpoch = ownerEpoch.value;
  const branchId = props.branchId;
  teacherListStatus.value = 'loading';
  try {
    const token = await getToken();
    if (requestedOwnerEpoch !== ownerEpoch.value) return;
    if (!token) throw new Error('No session for teacher list');
    const params = new URLSearchParams({ per_page: 'all', status: 'active' });
    if (branchId) params.set('branch_id', String(branchId));

    const res = await fetch(`/api/v1/teachers?${params.toString()}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (res.ok) {
      const json = await res.json();
      if (requestedOwnerEpoch !== ownerEpoch.value) return;
      const rows = Array.isArray(json?.data) ? json.data : (Array.isArray(json) ? json : []);
      const currentBranchId = branchId != null ? String(branchId) : '';
      const filteredRows = rows.filter((teacher) => {
        if ((teacher?.status || 'active') !== 'active') return false;
        if (!currentBranchId) return true;
        const branchIds = Array.isArray(teacher?.branch_ids)
          ? teacher.branch_ids.map((id) => String(id))
          : [];
        if (branchIds.length > 0) return branchIds.includes(currentBranchId);
        if (teacher?.branch_id == null) return false;
        return String(teacher.branch_id) === currentBranchId;
      });
      const dedupById = new Map();
      filteredRows.forEach((teacher) => dedupById.set(String(teacher.id), teacher));
      teacherList.value = Array.from(dedupById.values());
      teacherListStatus.value = 'ready';
      return;
    }
  } catch (e) {
    if (requestedOwnerEpoch === ownerEpoch.value) console.error('fetchTeachers', e);
  }
  if (requestedOwnerEpoch === ownerEpoch.value) teacherListStatus.value = 'error';
};

const fetchStudents = async () => {
  try {
    const token = await getToken();
    if (!token) return;
    const params = new URLSearchParams({ per_page: String(perfFlags.STUDENTS_PER_PAGE) });
    if (props.branchId) params.set('branch_id', String(props.branchId));
    params.set('status', 'active');
    const res = await fetch(`/api/v1/students?${params.toString()}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (res.ok) {
      const json = await res.json();
      studentList.value = json.data || json;
    }
  } catch (e) { console.error('fetchStudents', e); }
};

// ── Fetch subject list from campus subject management ──
const fetchSubjects = async () => {
  try {
    const token = await getToken();
    if (!token) return;
    const params = new URLSearchParams();
    if (props.branchId) params.set('branch_id', String(props.branchId));
    const res = await fetch(`/api/v1/subjects?${params}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (res.ok) {
      const list = await res.json();
      if (Array.isArray(list) && list.length > 0) {
        subjectList.value = list.map(s => s.name);
      }
    }
  } catch (e) { console.error('fetchSubjects', e); }
};

// ── Teacher: fetch own student-classes for schedule widget ──
const fetchTeacherClasses = async () => {
  if (!isTeacher.value) return;
  const branchId = props.branchId;
  const owner = ownerEpoch.value;
  const request = ++teacherScheduleRequest;
  const isCurrent = () => owner === ownerEpoch.value && request === teacherScheduleRequest;
  teacherScheduleLoading.value = teacherSchedule.value?.owner !== owner;
  teacherScheduleError.value = false;
  try {
    const token = await getToken();
    if (!isCurrent()) return;
    if (!token) throw new Error('Teacher schedule requires a session');
    // Include inactive/closed classes as well. Teachers may still need to fill
    // recent learning records for sessions that were attended before closure.
    const params = buildTeacherClassParams({ branchId, perPage: 200 });
    const res = await fetch(`/api/v1/student-classes?${params}`, {
      headers: { 'Authorization': `Bearer ${token}`, 'Accept': 'application/json' }
    });
    if (!res.ok) throw new Error(`Teacher classes request failed (${res.status})`);
    const json = await res.json();
    if (!isCurrent()) return;
    const rows = json.data || json || [];
    const classIds = rows
      .map((c) => Number(c.id || c.ID || 0))
      .filter((id) => id > 0);
    const byClass = classIds.length > 0 ? await getTeacherScheduleSessions(token, classIds) : {};
    if (isCurrent()) teacherSchedule.value = { owner, rows, byClass };
  } catch (error) {
    if (!isCurrent()) return;
    teacherScheduleError.value = true;
    console.error('fetchTeacherClasses', error);
  } finally {
    if (isCurrent()) teacherScheduleLoading.value = false;
  }
};

async function getTeacherScheduleSessions(token, classIds) {
  const now = new Date();
  const rangeStart = new Date(now.getFullYear(), now.getMonth() - 2, 1);
  const rangeEnd = new Date(now.getFullYear(), now.getMonth() + 2, 0);
  const start = `${rangeStart.getFullYear()}-${String(rangeStart.getMonth() + 1).padStart(2, '0')}-01`;
  const end = `${rangeEnd.getFullYear()}-${String(rangeEnd.getMonth() + 1).padStart(2, '0')}-${String(rangeEnd.getDate()).padStart(2, '0')}`;
  const { byClass } = await fetchClassSessions({
    token, studentClassIds: classIds, start, end, perPage: perfFlags.SESSION_MAX_PER_PAGE,
  });
  return byClass;
}

const fetchDirectorSessionsForCourses = async (courses) => {
  if (!isDirectorRole.value || !props.branchId) {
    directorSessionsByClassId.value = {};
    return;
  }
  const token = await getToken();
  if (!token) return;
  const classIds = (courses || [])
    .map((c) => Number(c.id || c.ID || 0))
    .filter((id) => id > 0);
  if (classIds.length === 0) {
    directorSessionsByClassId.value = {};
    return;
  }
  try {
    const now = new Date();
    const rangeStart = new Date(now.getFullYear(), now.getMonth() - 2, 1);
    const rangeEnd = new Date(now.getFullYear(), now.getMonth() + 2, 0);
    const startStr = `${rangeStart.getFullYear()}-${String(rangeStart.getMonth() + 1).padStart(2, '0')}-01`;
    const endStr = `${rangeEnd.getFullYear()}-${String(rangeEnd.getMonth() + 1).padStart(2, '0')}-${String(rangeEnd.getDate()).padStart(2, '0')}`;

    const { byClass } = await fetchClassSessions({
      token,
      branchId: props.branchId,
      studentClassIds: classIds,
      start: startStr,
      end: endStr,
      perPage: perfFlags.SESSION_MAX_PER_PAGE,
    });
    directorSessionsByClassId.value = byClass || {};
  } catch (e) {
    console.error('fetchDirectorSessionsForCourses', e);
    directorSessionsByClassId.value = {};
  }
};

// ── Teacher Schedule Computed ──

// Get the Monday of the current (offset) week
const weekStart = computed(() => {
  const today = new Date();
  const dow = today.getDay();  // 0=Sun
  const mondayOffset = dow === 0 ? -6 : 1 - dow;
  const d = new Date(today);
  d.setDate(today.getDate() + mondayOffset + weekOffset.value * 7);
  d.setHours(0, 0, 0, 0);
  return d;
});

const weekLabel = computed(() => {
  const start = weekStart.value;
  const end = new Date(start);
  end.setDate(start.getDate() + 6);
  const fmt = (d) => `${d.getMonth() + 1}/${d.getDate()}`;
  return `${fmt(start)} — ${fmt(end)}`;
});

const scheduleStatusPriority = (status) => {
  if (status === 'approved') return 4;
  if (status === 'pending') return 3;
  if (status === 'changes_requested') return 2;
  if (status === 'rejected') return 1;
  return 0;
};

const recordLookup = computed(() => {
  const map = new Map();
  for (const record of records.value || []) {
    const classId = Number(record.StudentClassID || 0);
    const date = String(record.SessionDate || '').slice(0, 10);
    if (!classId || !date) continue;
    const csId = Number(record.ClassSessionID || 0);
    if (csId > 0) {
      const exactKey = `cs:${csId}`;
      const prev = map.get(exactKey);
      if (!prev || scheduleStatusPriority(record.Status) > scheduleStatusPriority(prev.Status)) {
        map.set(exactKey, record);
      }
    }
    const dateKey = `${classId}|${date}`;
    const startTime = normalizeTime(record.StartTime || '');
    if (startTime) {
      const timeKey = `${classId}|${date}|${startTime}`;
      const prevT = map.get(timeKey);
      if (!prevT || scheduleStatusPriority(record.Status) > scheduleStatusPriority(prevT.Status)) {
        map.set(timeKey, record);
      }
      if (!(csId > 0)) {
        const unboundKey = `unbound:${timeKey}`;
        const prevU = map.get(unboundKey);
        if (!prevU || scheduleStatusPriority(record.Status) > scheduleStatusPriority(prevU.Status)) {
          map.set(unboundKey, record);
        }
      }
    }
    const prev = map.get(dateKey);
    if (!prev || scheduleStatusPriority(record.Status) > scheduleStatusPriority(prev.Status)) {
      map.set(dateKey, record);
    }
  }
  return map;
});

const normalizeTime = (timeStr) => {
  const raw = String(timeStr || '').trim();
  if (!raw) return '';
  const match = raw.match(/(\d{1,2}):(\d{2})/);
  if (!match) return '';
  const h = Math.max(0, Math.min(23, Number(match[1])));
  const m = Math.max(0, Math.min(59, Number(match[2])));
  if (!Number.isFinite(h) || !Number.isFinite(m)) return '';
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
};

const canonicalSubjectLabel = (s) => {
  const t = String(s || '').trim();
  if (!t) return '';
  const map = {
    Chinese: '國文', English: '英文', Math: '數學', Mathematics: '數學',
    Social: '社會', Science: '理化', Physics: '物理', Chemistry: '化學', Biology: '生物',
    自然: '理化',
  };
  return map[t] || t;
};

const subjectsMatch = (a, b) => canonicalSubjectLabel(a) === canonicalSubjectLabel(b);

const resolveStudentClassIdForCurrentForm = () => {
  const activeClassId = Number(_activeRecordRef.value?.StudentClassID || _activeRecordRef.value?.student_class_id || 0);
  if (activeClassId > 0) return activeClassId;
  const studentId = String(form.StudentID || '').trim();
  if (!studentId) return 0;
  let candidates = courseList.value.filter((course) => {
    if (String(course.student_id || course.StudentID || '') !== studentId) return false;
    return subjectsMatch(course.subject || course.Subject, form.Subject);
  });
  if (form.TeacherID) {
    const filtered = candidates.filter((course) => String(course.teacher_id || course.TeacherID || '') === String(form.TeacherID));
    if (filtered.length > 0) candidates = filtered;
  }
  return Number(candidates[0]?.id || candidates[0]?.ID || 0);
};

watch(
  () => [showModal.value, isEditing.value, form.StudentID, form.Subject, form.TeacherID, form.SessionDate, form.StartTime],
  ([visible, editing]) => {
    if (!visible || editing) return;
    // The teacher schedule already loads the summary for the bound class in openFromSchedule.
    if (isTeacher.value && _openedFromScheduleSession.value) return;
    const studentClassId = resolveStudentClassIdForCurrentForm();
    if (studentClassId <= 0) {
      dropPreviousCheckCard();
      resetPreviousSummaryState(); // a pending response is stale, and reselecting the course loads again
      return;
    }
    const sessionDate = String(form.SessionDate || '').slice(0, 10);
    const startTime = normalizeTime(form.StartTime) || String(form.StartTime || '').slice(0, 5);
    const current = previousSummaryContext.value;
    if (
      Number(current.studentClassId || 0) === studentClassId &&
      String(current.sessionDate || '') === sessionDate &&
      String(current.startTime || '') === (/^\d{1,2}:\d{2}/.test(startTime) ? startTime : '') &&
      Number(current.excludeId || 0) === 0
    ) {
      return;
    }
    void loadLatestApprovedSummary({ studentClassId, sessionDate, excludeId: 0 });
  }
);

const formatTimeForDisplay = (t) => {
  const n = normalizeTime(t);
  return n || '—';
};

const resolveCourseStartTime = (course, dateStr) => {
  const targetDow = dayOfWeekFromYmd(dateStr);
  const slots = [
    [course?.week, course?.time],
    [course?.week1, course?.time1],
    [course?.week2, course?.time2],
    [course?.week3, course?.time3],
    [course?.week4, course?.time4],
    [course?.week5, course?.time5],
    [course?.week6, course?.time6],
  ];

  for (const [dowRaw, timeRaw] of slots) {
    const dow = Number(dowRaw);
    const time = normalizeTime(timeRaw);
    if (dow === targetDow && time) return time;
  }

  return normalizeTime(
    course?.start_time
      || course?.time
      || course?.time1
      || course?.time2
      || course?.time3
      || course?.time4
      || course?.time5
      || course?.time6
  );
};

const computedEndTimeForClass = (course, startTime) => {
  const start = normalizeTime(startTime || course?.start_time || course?.time || course?.time1);
  if (!start) return '';
  const durationHours = Number(course?.duration_hours || 2);
  const durationMinutes = Number.isFinite(durationHours) ? Math.round(durationHours * 60) : 120;
  return addMinutesToTime(start, durationMinutes);
};

// Build schedule events from teacher's effective session dates (same source as director flow).
const buildEvents = (targetDates) => {
  const targetSet = new Set(targetDates.map((d) => String(d).slice(0, 10)));
  const myId = Number(props.userId || 0);
  const events = [];
  for (const sc of teacherClassList.value) {
    const classId = Number(sc.id || sc.ID || 0);
    if (!classId) continue;
    const allSessions = sessionDatesByClassId.value[String(classId)] || [];
    const rawSessions = deduplicateLearningRecordSessions(allSessions, normalizeTime);
    for (const rawSession of rawSessions) {
      if (rawSession?.isProjected) continue;
      const dateStr = String(rawSession?.date || '').slice(0, 10);
      if (!targetSet.has(dateStr)) continue;
      const startTime = normalizeTime(rawSession?.startTime) || resolveCourseStartTime(sc, dateStr);
      const endTime = normalizeTime(rawSession?.endTime) || computedEndTimeForClass(sc, startTime);
      const csId = Number(rawSession?.id || 0);
      const byCs = csId > 0 ? recordLookup.value.get(`cs:${csId}`) : null;
      const byTime = startTime ? recordLookup.value.get(`${classId}|${dateStr}|${startTime}`) : null;
      const byDate = recordLookup.value.get(`${classId}|${dateStr}`);
      // 已有 ClassSession id 時，只接受本堂或未綁堂的舊紀錄，不拿同時段／同日另一堂的紀錄。
      const byUnboundTime = startTime ? recordLookup.value.get(`unbound:${classId}|${dateStr}|${startTime}`) : null;
      const record = pickSessionRecord({ csId, byCs, byTime, byDate, byUnboundTime });
      const rowStatus = String(rawSession?.learningRecordStatus || '');
      const sessionStatus = String(rawSession?.status || '').toLowerCase();
      // 請假／取消堂次：一律不需填評量；與 SmartCalendar.evalBadge 的 LEAVE_STATUSES 行為對齊。
      // 後端 LR 已被 CourseLeaveCascadeService 作廢（VoidedAt），learning_record_status 回 'missing'，
      // 若未於此處攔截，評量頁會誤顯示「未填」並開放填寫 → 2026-04-17 修正。
      const isSubstituted = Number(rawSession?.learningRecordTeacherId || 0) > 0
        && Number(rawSession?.learningRecordTeacherId || 0) !== myId
        && myId > 0;
      const sessionStarted = isSessionStarted(dateStr, startTime);
      // Only use a list row for status fallback when it is bound to this ClassSession
      // (avoid one unbound legacy LR painting every same-slot occurrence as 待審).
      const statusSource = byCs
        || (record && csId > 0 && Number(record.ClassSessionID || 0) === csId ? record : null);
      const sessionState = resolveLearningSessionState({
        sessionStatus,
        learningRecordStatus: rowStatus,
        recordStatus: statusSource?.Status,
        recordHasBody: !!(statusSource && hasLearningRecordBody(statusSource)),
        learningRecordBodyFilled: !!rawSession?.learningRecordBodyFilled,
        isSubstituted,
        sessionStarted,
      });
      const isLeaveSession = sessionState.isLeave;
      const isCancelledSession = sessionState.isCancelled;
      const isAbsentSession = sessionState.isAbsent;
      if (isTeacher.value && isCancelledSession) continue;
      const formStatus = sessionState.formStatus;
      const apiLrId = rawSession?.learningRecordId != null ? Number(rawSession.learningRecordId) : null;
      const recordId = sessionRecordId({ apiLrId, csId, byCs, byTime, byUnboundTime });

      // 請假／取消／缺席：永遠鎖定不可填；其他沿用既有規則（代課 or 尚未開始）。
      const fillLocked = sessionState.fillLocked;
      const student = studentList.value.find(s => String(s.id) === String(sc.student_id || sc.StudentID));
      const studentName = student?.name || sc.student_name || `學生#${sc.student_id || sc.StudentID}`;
      const eventKey = csId > 0 ? `cs-${csId}` : `${classId}-${dateStr}-${startTime || ''}`;
      const fillLockReason = sessionState.fillLockReason;

      events.push({
        key: eventKey,
        owner: teacherSchedule.value?.owner,
        classSessionId: csId || null,
        classId,
        branchId: rawSession.branchId ?? props.branchId,
        studentId: sc.student_id || sc.StudentID,
        studentName,
        subject: sc.subject || sc.Subject || '?',
        subjectName: sc.subject_name || sc.subject || sc.Subject || '?',
        date: dateStr,
        startTime,
        endTime,
        timeRange: endTime ? `${startTime}~${endTime}` : startTime,
        // 請假／取消／缺席：不綁 recordId，避免誤觸 canEdit 分支開啟評量 modal。
        recordId: sessionState.recordIdAllowed ? (recordId || null) : null,
        formStatus: isSubstituted ? 'substituted' : formStatus,
        formStatusLabel: isSubstituted ? '代課' : sessionState.label,
        fillLocked,
        fillLockReason,
        isSubstituted,
        isLeave: isLeaveSession,
        isCancelled: isCancelledSession,
        isAbsent: isAbsentSession,
      });
    }
  }
  return events;
};

const todayStr = computed(() => localTodayYmd());

const todayEvents = computed(() => {
  const events = buildEvents([todayStr.value]);
  return events.sort((a, b) => a.startTime.localeCompare(b.startTime));
});

const weekDays = computed(() => {
  const days = [];
  const todayDate = todayStr.value;
  for (let i = 0; i < 7; i++) {
    const d = new Date(weekStart.value);
    d.setDate(weekStart.value.getDate() + i);
    const dateStr = formatLocalDate(d);
    const dayNames = ['日', '一', '二', '三', '四', '五', '六'];
    const events = buildEvents([dateStr]).sort((a, b) => a.startTime.localeCompare(b.startTime));
    days.push({
      date: dateStr,
      label: `週${dayNames[d.getDay()]}`,
      shortDate: `${d.getMonth() + 1}/${d.getDate()}`,
      isToday: dateStr === todayDate,
      events,
      // 只計算真正「未填」（請假／取消因 formStatus 被改為 leave/cancelled，已自動排除）。
      missingCount: events.filter((ev) => ev.formStatus === 'missing').length,
    });
  }
  return days;
});

const weekHasEvents = computed(() => weekDays.value.some((day) => day.events.length > 0));
const weekTotalMissingCount = computed(() => weekDays.value.reduce((sum, day) => sum + day.missingCount, 0));
const unfilledShortcutCount = computed(() => isTeacher.value ? weekTotalMissingCount.value : kpiUnfilledCount.value);

const findTeacherCourseForStudent = (studentId) => {
  if (!studentId) return null;
  return teacherClassList.value.find((sc) => String(sc.student_id || sc.StudentID) === String(studentId)) || null;
};

const resolveTeacherFormDefaults = ({ studentId = '', dateStr = localTodayYmd() } = {}) => {
  const targetDate = String(dateStr || localTodayYmd()).slice(0, 10);
  const dayEvents = buildEvents([targetDate]).sort((a, b) => String(a.startTime || '').localeCompare(String(b.startTime || '')));
  const matchingEvents = studentId
    ? dayEvents.filter((ev) => String(ev.studentId || '') === String(studentId))
    : dayEvents;
  const chosenEvent = matchingEvents[0] || null;
  if (chosenEvent) {
    return {
      StudentID: chosenEvent.studentId || '',
      ClassSessionID: chosenEvent.classSessionId || 0,
      Subject: chosenEvent.subject || '數學',
      SessionDate: chosenEvent.date || targetDate,
      StartTime: chosenEvent.startTime || '18:00',
      EndTime: chosenEvent.endTime || addMinutesToTime(chosenEvent.startTime || '18:00', 120),
    };
  }

  const fallbackCourse = studentId
    ? findTeacherCourseForStudent(studentId)
    : (teacherClassList.value[0] || null);
  if (!fallbackCourse) return null;

  const fallbackStartTime = resolveCourseStartTime(fallbackCourse, targetDate) || '18:00';
  const fallbackEndTime = computedEndTimeForClass(fallbackCourse, fallbackStartTime) || addMinutesToTime(fallbackStartTime, 120);
  return {
    StudentID: studentId || fallbackCourse.student_id || fallbackCourse.StudentID || '',
    ClassSessionID: 0,
    Subject: fallbackCourse.subject || fallbackCourse.Subject || '數學',
    SessionDate: targetDate,
    StartTime: fallbackStartTime,
    EndTime: fallbackEndTime,
  };
};

const applyTeacherFormDefaults = ({ studentId = '', preserveStudent = false } = {}) => {
  if (!isTeacher.value || isEditing.value || _openedFromScheduleSession.value > 0) return;
  const defaults = resolveTeacherFormDefaults({
    studentId: preserveStudent ? (studentId || form.StudentID) : studentId,
    dateStr: form.SessionDate || localTodayYmd(),
  });
  if (!defaults) return;
  Object.assign(form, {
    StudentID: preserveStudent ? (defaults.StudentID || form.StudentID) : (defaults.StudentID || ''),
    ClassSessionID: defaults.ClassSessionID || 0,
    Subject: defaults.Subject || form.Subject || '數學',
    SessionDate: defaults.SessionDate || form.SessionDate || localTodayYmd(),
    StartTime: defaults.StartTime || form.StartTime || '18:00',
    EndTime: defaults.EndTime || form.EndTime || '20:00',
  });
};

/** 主任新增評量：依學生、日期、科目（與老師）對應課程與堂次，帶入並鎖定上課時間。 */
const syncFormTimesFromCourseSchedule = () => {
  if (!isDirectorRole.value || !showModal.value || isEditing.value || forceReadOnly.value) return;
  if (!form.StudentID || !form.SessionDate || !form.Subject) {
    formTimesFromBinding.value = false;
    return;
  }
  const sid = String(form.StudentID);
  const dateStr = String(form.SessionDate).slice(0, 10);

  let candidates = courseList.value.filter((c) => {
    if (String(c.student_id || c.StudentID) !== sid) return false;
    if (!subjectsMatch(c.subject || c.Subject, form.Subject)) return false;
    return true;
  });

  if (form.TeacherID) {
    const withT = candidates.filter((c) => String(c.teacher_id || c.TeacherID) === String(form.TeacherID));
    if (withT.length) candidates = withT;
  }

  const course = candidates[0];
  if (!course) {
    formTimesFromBinding.value = false;
    return;
  }

  const classId = Number(course.id || course.ID || 0);
  const sessions = directorSessionsByClassId.value[String(classId)] || [];
  const daySessions = sessions.filter((s) => {
    if (s?.isProjected) return false;
    if (String(s.date || '').slice(0, 10) !== dateStr) return false;
    const st = String(s.status || '').toLowerCase();
    return st !== 'cancelled' && st !== 'leave';
  });
  // 只信任落在當日候選堂次內的 id（手動換學生／日期後舊 id 會過期）。
  const formCsId = Number(form.ClassSessionID || 0);
  const daySession = selectFormDaySession(daySessions, {
    classSessionId: daySessions.some((s) => Number(s.id) === formCsId) ? formCsId : 0,
    startTime: form.StartTime,
    normalizeTime,
  });

  if (daySession && daySession.id) {
    form.ClassSessionID = Number(daySession.id);
    form.StartTime = normalizeTime(daySession.startTime) || form.StartTime;
    form.EndTime = normalizeTime(daySession.endTime) || addMinutesToTime(form.StartTime, 120);
    formTimesFromBinding.value = true;
    return;
  }

  const start = resolveCourseStartTime(course, dateStr);
  const end = computedEndTimeForClass(course, start);
  if (start) {
    form.ClassSessionID = 0;
    form.StartTime = start;
    form.EndTime = end || addMinutesToTime(start, 120);
    formTimesFromBinding.value = true;
  } else {
    formTimesFromBinding.value = false;
  }
};

const openFromSchedule = (ev) => {
  _clearForm();
  forceReadOnly.value = false;
  Object.assign(form, {
    StudentID: ev.studentId,
    TeacherID: props.userId,
    ClassSessionID: ev.classSessionId || 0,
    Subject: ev.subject,
    SessionDate: ev.date,
    StartTime: normalizeTime(ev.startTime) || String(ev.startTime || '').slice(0, 5),
    EndTime: normalizeTime(ev.endTime) || String(ev.endTime || '').slice(0, 5),
  });
  void loadLatestApprovedSummary({
    studentClassId: Number(ev.classId || 0),
    sessionDate: ev.date || form.SessionDate || '',
    excludeId: 0,
  });
  _openedFromScheduleSession.value = ev.classSessionId || -1;
  formTimesFromBinding.value = false;
  showModal.value = true;
  const hasDraft = loadDraft();
  if (hasDraft) {
    console.log('[LR] Restored auto-saved draft');
  }
};

async function openScheduleLesson(lesson, event) {
  if (lesson.owner !== ownerEpoch.value) return;
  const trigger = event.currentTarget;
  scheduleOpenController?.abort();
  const controller = new AbortController();
  scheduleOpenController = controller;
  scheduleOpenErrorKey.value = null;
  const owner = ownerEpoch.value;
  const context = contextEpoch.value;
  const stillSelected = () => !controller.signal.aborted && owner === ownerEpoch.value
    && context === contextEpoch.value && !showModal.value;

  if (lesson.recordId) {
    const record = await findTargetRecord(lesson.recordId, lesson, controller.signal, row =>
      !Number(row.ClassSessionID || 0)
        && Number(row.StudentClassID || row.student_class_id) === lesson.classId
        && String(row.SessionDate || '').slice(0, 10) === lesson.date
        && normalizeTime(row.StartTime) === lesson.startTime);
    if (!stillSelected()) return;
    if (!record) {
      scheduleOpenErrorKey.value = lesson.key;
      trigger?.focus({ preventScroll: true });
      return;
    }
    openRecordAction(record);
  } else {
    if (!stillSelected()) return;
    openFromScheduleMaybe(lesson);
  }
  if (!showModal.value) return;
  scheduleActionTrigger.value = trigger;
}

watch([ownerEpoch, scheduleView, weekOffset, pageMode], () => {
  scheduleOpenController?.abort();
  scheduleOpenErrorKey.value = null;
}, { flush: 'sync' });

const openFromScheduleMaybe = (ev, handoff) => {
  if (ev?.isSubstituted) {
    alert('此堂已由代課老師處理');
    return;
  }
  if (ev?.isLeave || ev?.isCancelled) {
    // 請假／取消堂次不需填評量；即使使用者誤觸也不開啟 modal。
    return;
  }
  if (!ev?.recordId && ev?.fillLocked) {
    alert(ev.fillLockReason || '上課開始後開放填寫');
    return;
  }
  if (ev?.recordId) {
    if (handoff) void openTargetRecord(ev.recordId, handoff.target, handoff.signal);
    return;
  }
  openFromSchedule(ev);
};

// ── Fetch Records ──
/**
 * 建構 GET /api/v1/learning-records 的查詢參數。
 *
 * 特殊 options：
 *   - beforeId (number)：若指定，以 keyset 模式發送（`before_id=N`，不帶 `page`）；
 *     用於 loadAllRecords 避免 OFFSET 分頁的 sliding window 問題（Slack pagination 規範）。
 *
 * 時間窗口（預設 90 天）：當使用者未設定 start_date、未點「查看全部歷史」、
 * 且目前 tab 不是待審/需修改時，自動注入 `start_date = today - WINDOW_DAYS`。
 */
const _buildRecordsParams = (page = 1, { beforeId = null } = {}) => {
  const params = new URLSearchParams();
  if (props.branchId) params.set('branch_id', props.branchId);
  applyLearningStudent(params, historyStudent.value?.id, filters.student_name.trim());
  if (targetStudentClassIds.value.length) params.set('student_class_ids', targetStudentClassIds.value.join(','));
  if (fillRateAttendance.value && onlyUnfilled.value) params.set('fill_rate_attendance', '1');
  if (filters.teacher_name.trim()) params.set('teacher_name', filters.teacher_name.trim());
  // 起始 > 結束時不送 API，由 dateRangeError 顯示 inline 錯誤
  if (!dateRangeError.value) {
    if (filters.start_date) {
      params.set('start_date', filters.start_date);
    } else {
      const auto = resolvedDefaultWindowStart.value;
      if (auto) params.set('start_date', auto);
    }
    if (filters.end_date) params.set('end_date', filters.end_date);
  }
  // 家長留言篩選改走伺服器端，確保跨頁/跨日期的留言紀錄都撈得到（#138/#139／awaiting_reply）。
  if (feedbackFilter.value === 'has' || feedbackFilter.value === 'unread' || feedbackFilter.value === 'awaiting_reply') {
    params.set('feedback', feedbackFilter.value);
  }
  // 主任審核分頁改走伺服器端 status 篩選，讓列表＝該工作佇列全量（分頁載入）。
  if (isDirectorRole.value && !isTeacher.value) {
    const tabStatus = {
      pending: 'pending',
      changes_requested: 'changes_requested',
      approved: 'approved',
      rejected: 'rejected',
    }[reviewTab.value];
    if (tabStatus) params.set('status', tabStatus);
  }
  params.set('sort', 'session_date');
  params.set('per_page', String(perfFlags.LR_DEFAULT_PER_PAGE));
  if (beforeId != null) {
    // Keyset branch — backend 嚴格忽略 page 參數，前端亦不送 page 以避免誤解
    params.set('before_id', String(beforeId));
  } else {
    params.set('page', String(page));
  }
  return params;
};

/** 日期 range 變更 handler：僅在無防呆錯誤時送出 API。 */
const onDateRangeChange = () => {
  if (dateRangeError.value) return;
  fetchRecords();
};

/** 清除所有篩選條件，常用於空狀態 CTA。預設時間窗口一併恢復。 */
const clearAllFilters = () => {
  clearHistoryStudent();
  filters.student_name = '';
  filters.teacher_name = '';
  filters.start_date = '';
  filters.end_date = '';
  filters.subject = '';
  clearTargetStudentClasses(false);
  fillRateAttendance.value = false;
  teacherPriorityFilter.value = 'all';
  defaultWindowDisabled.value = false;
  fetchRecords();
};

async function clearAdvancedFilters() {
  clearAllFilters();
  await nextTick();
  document.getElementById('lr-advanced-filters-toggle')?.focus({ preventScroll: true });
}

async function clearFilterDates() {
  filters.start_date = '';
  filters.end_date = '';
  fetchRecords();
  await nextTick();
  document.getElementById('lr-filter-start')?.focus({ preventScroll: true });
}

/** Drop the 待補評量 course-id scope (its chip's ✕, or 清除篩選). */
function clearTargetStudentClasses(refetch = true) {
  if (!targetStudentClassIds.value.length) return;
  targetStudentClassIds.value = [];
  targetStudentLabel.value = '';
  if (refetch) fetchRecords();
}

// 抓主任審核分頁 badge 用的伺服器端全量 per-status 計數（#139/#595）。
// 與列表查詢分離，不帶 status/feedback，故得到該分校全量、權威的各狀態總數。
const fetchStatusCounts = (isCurrent = () => true) => runCountsRead(async () => {
  const requestEpoch = ++countsRequestEpoch;
  const scopeEpoch = ownerEpoch.value;
  const owner = JSON.stringify([props.userId, props.branchId, props.userRole]);
  const ownerIsCurrent = () => owner === JSON.stringify([props.userId, props.branchId, props.userRole]);
  if (!isDirectorRole.value || isTeacher.value) return;
  try {
    const token = await getToken();
    if (!token || !ownerIsCurrent() || scopeEpoch !== ownerEpoch.value) return false;
    const params = new URLSearchParams({ with_status_counts: '1', per_page: '1' });
    if (props.branchId) params.set('branch_id', props.branchId);
    const res = await fetch(`/api/v1/learning-records?${params.toString()}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (!res.ok) return;
    const data = await res.json();
    if (!ownerIsCurrent() || !isCurrent() || scopeEpoch !== ownerEpoch.value || requestEpoch !== countsRequestEpoch
      || !data.status_counts || !['pending', 'approved', 'changes_requested', 'rejected'].every(key => Number.isFinite(Number(data.status_counts[key] ?? 0)))) return false;
    serverStatusCounts.value = data.status_counts;
    return true;
  } catch (e) {
    console.error('[LR] fetchStatusCounts failed', e);
  }
});

const validOffsetRecords = data => Array.isArray(data?.data)
  && ['current_page', 'last_page', 'total'].every(key => Number.isInteger(data[key]))
  && data.current_page >= 1 && data.last_page >= 1 && data.total >= data.data.length;

const fetchRecords = () => runRecordsRead(async () => {
  const requestEpoch = ++recordsRequestEpoch;
  loadingAll.value = false; // A replacement query retires the old load-all owner.
  const scopeEpoch = ownerEpoch.value;
  const owner = [props.userId, props.branchId].map(String).join(':');
  const ownerIsCurrent = () => owner === [props.userId, props.branchId].map(String).join(':')
    && scopeEpoch === ownerEpoch.value && requestEpoch === recordsRequestEpoch;
  try {
    const token = await getToken();
    if (!ownerIsCurrent()) return false;
    if (!token) throw new Error('Login required');
    recordsLoadError.value = '';
    recordsPagination.value = { ...recordsPagination.value, loading: true };

    const params = _buildRecordsParams(1);
    const res = await fetch(`/api/v1/learning-records?${params.toString()}`, {
      headers: { 'Authorization': `Bearer ${token}` }
    });

    if (!res.ok) throw new Error('Fetch failed');

    const data = await res.json();
    if (!ownerIsCurrent()) return false;
    if (!validOffsetRecords(data) || !matchesLearningStudent(data.data, historyStudent.value?.id)) throw new Error('Invalid records page');
    records.value = data.data;
    for (const [recordId, refreshEpoch] of teacherChangesRefreshing) {
      if (requestEpoch >= refreshEpoch) teacherChangesRefreshing.delete(recordId);
    }
    recordsPagination.value = {
      currentPage: data.current_page || 1,
      lastPage: data.last_page || 1,
      total: data.total || 0,
      loading: false,
    };
    recordsSettled.value = true;
    return true;
  } catch (e) {
    if (!ownerIsCurrent()) return false;
    recordsSettled.value = true;
    console.error(e);
    recordsLoadError.value = '請檢查網路連線後再試一次。原有資料仍會保留。';
    recordsPagination.value = { ...recordsPagination.value, loading: false };
    return false;
  }
});

/**
 * 抓取指定頁或指定 before_id 的記錄並合併到 records.value，回傳載入結果統計。
 * 抽出為共用函式，供 loadMoreRecords（OFFSET）與 loadAllRecords（keyset）使用。
 *
 * @param {number} targetPage - OFFSET 模式下的頁數（忽略於 keyset 模式）
 * @param {{ beforeId?: number|null }} opts - beforeId 非空時改用 keyset 模式
 */
const _fetchRecordsPage = async (targetPage, { beforeId = null } = {}) => {
  const requestEpoch = recordsRequestEpoch, scopeEpoch = ownerEpoch.value;
  const owner = JSON.stringify([props.userId, props.branchId, props.userRole]);
  const ownerIsCurrent = () => requestEpoch === recordsRequestEpoch && scopeEpoch === ownerEpoch.value
    && owner === JSON.stringify([props.userId, props.branchId, props.userRole]);
  const params = _buildRecordsParams(targetPage, { beforeId });
  const token = await getToken();
  if (!ownerIsCurrent()) return { ok: false, reason: 'superseded' };
  if (!token) return { ok: false, reason: 'no-token' };

  const res = await fetch(`/api/v1/learning-records?${params.toString()}`, {
    headers: { 'Authorization': `Bearer ${token}` }
  });
  if (!ownerIsCurrent()) return { ok: false, reason: 'superseded' };
  if (!res.ok) {
    const body = await res.text().catch(() => '');
    console.error('[LR] fetch page failed:', res.status, body);
    return { ok: false, reason: 'http', status: res.status };
  }

  const data = await res.json();
  if (!ownerIsCurrent()) return { ok: false, reason: 'superseded' };
  const isKeyset = beforeId != null;
  if (!matchesLearningStudent(data?.data, historyStudent.value?.id) || !(isKeyset ? data.pagination === 'keyset' : validOffsetRecords(data))) {
    return { ok: false, reason: 'invalid-response' };
  }
  const newRows = data.data;
  const existingIds = new Set(records.value.map(r => Number(r.id)));
  const deduped = newRows.filter(r => !existingIds.has(Number(r.id)));
  records.value = [...records.value, ...deduped];
  const pg = recordsPagination.value;
  // Keyset 回應無 current_page/last_page/total，僅推算已載入筆數與 next_before_id
  if (!isKeyset) {
    pg.currentPage = data.current_page || targetPage;
    pg.lastPage = data.last_page || pg.lastPage;
    pg.total = data.total || pg.total;
  }
  const minIdInPage = newRows.length > 0
    ? newRows.reduce((min, r) => (Number(r.id) < min ? Number(r.id) : min), Number.POSITIVE_INFINITY)
    : null;
  return {
    ok: true,
    added: deduped.length,
    returned: newRows.length,
    minId: Number.isFinite(minIdInPage) ? minIdInPage : null,
    nextBeforeId: data.next_before_id ?? (Number.isFinite(minIdInPage) ? minIdInPage : null),
    isKeyset,
    data,
  };
};

function markIncomplete(page, reason) {
  if (page === recordsPagination.value && reason !== 'superseded') {
    recordsLoadError.value = '上課紀錄尚未載入完整，請重新載入。';
  }
}

const loadMoreRecords = async () => {
  const pg = recordsPagination.value;
  if (pg.loading || pg.currentPage >= pg.lastPage) return;
  pg.loading = true;
  try {
    const result = await _fetchRecordsPage(pg.currentPage + 1);
    if (!result.ok) {
      markIncomplete(pg, result.reason);
      return;
    }
    if (result.added === 0 && result.returned === 0) {
      // 真正沒有更多資料；更新 lastPage 以避免使用者再次點擊
      pg.lastPage = pg.currentPage;
    } else if (result.added === 0 && result.returned > 0) {
      // 後端回傳了記錄但 ID 全部重複——通常是瀏覽器/CDN 快取舊頁。
      // 更新 currentPage 推進而不顯示誤導的「沒有更多」alert。
      console.warn('[LR] 載入更多回傳重複資料，可能為快取問題；推進 currentPage');
    } else {
      console.log(`[LR] 載入 ${result.added} 筆更早記錄（目前共 ${records.value.length} / ${pg.total}）`);
    }
  } catch (e) {
    console.error('[LR] load more error:', e);
    markIncomplete(pg);
  } finally {
    pg.loading = false;
  }
};

// The first screen is date-sorted. Only an id-sorted response can supply a safe cursor for backdated lessons.
const loadAllRecords = async () => {
  const loadEpoch = recordsRequestEpoch, scopeEpoch = ownerEpoch.value;
  const pg = recordsPagination.value;
  if (pg.loading || loadingAll.value) return;
  if (records.value.length === 0) return;
  loadingAll.value = true;
  pg.loading = true;
  const MAX_ROUNDS = 100;
  let rounds = 0;
  try {
    let anchor = pg.nextBeforeId ?? 0;

    while (rounds < MAX_ROUNDS && loadEpoch === recordsRequestEpoch && scopeEpoch === ownerEpoch.value) {
      rounds += 1;
      const result = await _fetchRecordsPage(0, { beforeId: anchor });
      if (!result.ok) {
        markIncomplete(pg, result.reason);
        return;
      }
      if (result.returned === 0 || result.data.has_more === false) {
        pg.total = records.value.length;
        pg.currentPage = pg.lastPage;
        return;
      }
      const nextAnchor = Number(result.nextBeforeId);
      if (!Number.isSafeInteger(nextAnchor) || nextAnchor <= 0 || (anchor && nextAnchor >= anchor)) {
        markIncomplete(pg);
        return;
      }
      pg.nextBeforeId = nextAnchor;
      anchor = nextAnchor;
    }
    if (rounds >= MAX_ROUNDS) {
      alert(`安全上限：已載入 ${records.value.length} 筆，如需更多請手動再按一次「載入全部」`);
    }
  } catch (e) {
    console.error('[LR] load all error:', e);
    markIncomplete(pg);
  } finally {
    if (loadEpoch === recordsRequestEpoch && scopeEpoch === ownerEpoch.value) loadingAll.value = false;
    pg.loading = false;
  }
};

// ── Modal ──
const _fillForm = (record) => {
  if (showModal.value) closeModal();
  isEditing.value = true;
  formTimesFromBinding.value = false;
  _activeRecordRef.value = record;
  teacherCommentContent.value = record?.teacher_comment?.content || '';
  teacherCommentError.value = '';
  feedbackReplyDraft.value = '';
  feedbackReplyError.value = '';
  Object.assign(form, {
    id: record.id,
    StudentID: Number(record.student_id) || '',
    TeacherID: Number((record.effective_teacher_id ?? record.TeacherID) || 0) || '',
    ClassSessionID: Number(record.ClassSessionID) || 0,
    Subject: canonicalSubjectLabel(record.Subject) || record.Subject || '',
    SessionDate: record.SessionDate,
    StartTime: normalizeTime(record.StartTime) || String(record.StartTime || '').match(/(\d{1,2}:\d{2})/)?.[1] || '',
    EndTime: normalizeTime(record.EndTime) || String(record.EndTime || '').match(/(\d{1,2}:\d{2})/)?.[1] || '',
    HomeworkStatus: record.HomeworkStatus || 'completed',
    QuizScore: record.QuizScore || '',
    Progress: record.Progress || '',
    NextHomework: record.NextHomework || '',
    NextWeekTestScope: record.NextWeekTestScope || '',
    Performance: record.Performance || 'good',
    Comment: record.Comment || '',
    StuckPoints: record.StuckPoints || '',
    Remedy: record.Remedy || '',
    NextCheck: record.NextCheck || '',
    CheckResult: record.CheckResult || '',
    CheckOfRecordID: record.CheckOfRecordID || null,
    CheckText: '',
    Status: record.Status,
    ReviewNote: record.ReviewNote || ''
  });
  const studentClassId = Number(record.StudentClassID || record.student_class_id || 0);
  void loadLatestApprovedSummary({
    studentClassId,
    sessionDate: form.SessionDate || record.SessionDate || '',
    excludeId: Number(record.id || 0),
  });
};

const _clearForm = () => {
  if (showModal.value) closeModal();
  isEditing.value = false;
  formTimesFromBinding.value = false;
  _activeRecordRef.value = null;
  teacherCommentContent.value = '';
  teacherCommentError.value = '';
  teacherCommentSaving.value = false;
  feedbackReplyDraft.value = '';
  feedbackReplyError.value = '';
  feedbackReplySaving.value = false;
  Object.assign(form, {
    id: null,
    StudentID: '',
    TeacherID: isTeacher.value ? props.userId : '',
    ClassSessionID: 0,
    Subject: '數學',
    SessionDate: localTodayYmd(),
    StartTime: '18:00',
    EndTime: '20:00',
    HomeworkStatus: 'completed',
    QuizScore: '',
    Progress: '',
    NextHomework: '',
    NextWeekTestScope: '',
    Performance: 'good',
    Comment: '',
    StuckPoints: '',
    Remedy: '',
    NextCheck: '',
    CheckResult: '',
    CheckOfRecordID: null,
    CheckText: '',
    Status: 'pending',
    ReviewNote: ''
  });
  if (isTeacher.value) {
    applyTeacherFormDefaults();
  }
  resetPreviousSummaryState();
};

const _attachTextareaResize = () => {
  nextTick(() => {
    document.querySelectorAll('.lr-modal textarea').forEach(el => {
      el.addEventListener('input', function () {
        this.style.height = 'auto';
        this.style.height = this.scrollHeight + 'px';
      });
    });
  });
};

const openModal = (record = null) => {
  if (!record && isTeacher.value) {
    alert('請從上方課表點選堂次後填寫評量。');
    return;
  }
  showAllCommentPhrases.value = false;
  forceReadOnly.value = false;
  if (record) {
    _fillForm(record);
  } else {
    _clearForm();
  }
  showModal.value = true;
  nextTick(() => {
    if (!record && isDirectorRole.value && !forceReadOnly.value) {
      syncFormTimesFromCourseSchedule();
    }
  });
  _attachTextareaResize();
};

const viewRecord = (record) => {
  showAllCommentPhrases.value = false;
  forceReadOnly.value = true;
  replyMode.value = pageMode.value === 'parent_messages' || Boolean(record?.parent_feedback);
  _fillForm(record);
  showModal.value = true;
  markParentFeedbackRead(record);
  markTeacherCommentRead(record);
  _attachTextareaResize();
};

const focusEditorOnOpen = (event) => {
  event.preventDefault();
  const replyField = replyMode.value && feedbackReplyTextareaEl.value;
  if (replyField) {
    replyField.closest('.lr-parent-feedback-box')?.scrollIntoView({ block: 'center' });
    replyField.focus({ preventScroll: true });
    return;
  }
  editorCloseButton.value?.$el?.focus({ preventScroll: true });
};

const restoreEditorFocus = (event) => {
  event.preventDefault();
  const scheduleTrigger = scheduleActionTrigger.value;
  const target = scheduleTrigger || editorTrigger;
  scheduleActionTrigger.value = null;
  editorTrigger = null;
  if (target?.isConnected) target.focus({ preventScroll: true });
  else if (scheduleTrigger) document.querySelector('[data-guide="learning-teacher-schedule"]')?.focus({ preventScroll: true });
};

const editRecord = (record) => {
  showAllCommentPhrases.value = false;
  forceReadOnly.value = false;
  replyMode.value = false;
  _fillForm(record);
  showModal.value = true;
  markTeacherCommentRead(record);
  if (record.Status !== 'approved') {
    loadDraft();
  }
  _attachTextareaResize();
};

const closeModal = ({ preserveDraft = true } = {}) => {
  scheduleOpenController?.abort();
  closeAuthorSnapshots();
  contextEpoch.value += 1;
  if (_draftThrottleTimer.value) {
    clearTimeout(_draftThrottleTimer.value);
    _draftThrottleTimer.value = null;
  }
  if (preserveDraft) saveDraft();
  draftStatusText.value = '';
  draftSaveError.value = false;
  showAllCommentPhrases.value = false;
  replyMode.value = false;
  showModal.value = false;
  draftPlanUnitIds.value = null;
  resetPreviousSummaryState();
  _openedFromScheduleSession.value = 0;
  if (isTeacher.value) refreshDraftList();
};

const downloadingPng = ref(false);
const downloadToast = ref('');

const downloadSingleRecord = async () => {
  if (downloadingPng.value) return;
  downloadingPng.value = true;
  downloadToast.value = '';
  try {
    const rec = _activeRecordRef.value;
    if (!rec) throw new Error('無評量記錄');

    const studentName = currentStudentName.value || rec.student_name || '未命名學生';
    // Backend is the single source for effective instructor; export must not re-infer.
    const teacherName = rec.teacher_name || '未指派';
    const sessionDate = form.SessionDate || rec.SessionDate || '';
    const branchNames = { 1: '興隆校', 2: '新店校', 3: '大安校', 4: '木柵校' };
    const branchName = branchNames[Number(props.branchId)] || '台北全真一對一補習班';

    const recordForExport = {
      ...rec,
      Subject: form.Subject || rec.Subject || '',
      SessionDate: sessionDate,
      StartTime: form.StartTime || rec.StartTime || '',
      EndTime: form.EndTime || rec.EndTime || '',
      HomeworkStatus: form.HomeworkStatus || rec.HomeworkStatus || '',
      QuizScore: form.QuizScore ?? rec.QuizScore ?? '',
      Progress: form.Progress ?? rec.Progress ?? '',
      NextHomework: form.NextHomework ?? rec.NextHomework ?? '',
      NextWeekTestScope: form.NextWeekTestScope ?? rec.NextWeekTestScope ?? '',
      Performance: form.Performance || rec.Performance || '',
      Comment: form.Comment || rec.Comment || '',
      Content: rec.Content || form.Comment || '',
      Status: form.Status || rec.Status || '',
    };

    const blob = await generateStudentCardPng(
      studentName,
      [recordForExport],
      teacherName,
      sessionDate,
      branchName,
    );

    const safeName = studentName.replace(/[\\/:*?"<>|]/g, '_');
    const safeDate = sessionDate.replace(/\//g, '-');
    downloadBlob(blob, `評量_${safeName}_${safeDate}.png`);

    downloadToast.value = '已下載圖檔';
    setTimeout(() => { downloadToast.value = ''; }, 2000);
  } catch (err) {
    console.error('Single record export failed:', err);
    downloadToast.value = '下載失敗，請稍後再試';
    setTimeout(() => { downloadToast.value = ''; }, 3000);
  } finally {
    downloadingPng.value = false;
  }
};

const focusTeacherSchedule = async () => {
  if (feedbackFilter.value !== 'all') {
    feedbackFilter.value = 'all';
    await nextTick();
  }
  const scheduleEl = document.querySelector('[data-guide="learning-teacher-schedule"]');
  if (!scheduleEl) return;
  scheduleEl.focus({ preventScroll: true });
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  scheduleEl.scrollIntoView({ behavior: reduceMotion ? 'instant' : 'smooth', block: 'start' });
};

const switchToTeacherLogin = async () => {
  const confirmed = window.confirm('將先登出目前帳號，並回到登入頁供老師登入。是否繼續？');
  if (!confirmed) return;
  try {
    await supabase.auth.signOut();
  } catch (e) {
    console.error('signOut failed', e);
  }
  localStorage.removeItem('alltrue_session');
  window.location.reload();
};

const planUnitsRef = ref(null);
const draftPlanUnitIds = ref(null); // ticks restored from a draft (issue 4970 step 5)
// A draft selection belongs to one lesson: drop it at once when the lesson changes (loadDraft sets the new one after).
watch(() => form.ClassSessionID, () => { draftPlanUnitIds.value = null; }, { flush: 'sync' });
const submitForm = async () => {
  if (timeLockMessage.value) {
    alert(timeLockMessage.value);
    return;
  }
  if (isReadOnly.value) return;
  if (isTeacher.value && Number(form.ClassSessionID || 0) <= 0) {
    alert('請從課表點選該堂課進入評量，系統會自動帶入並鎖定上課時間。');
    return;
  }
  if (submitInFlight.value || isRollingBack(_activeRecordRef.value)) return;
  // PR 6094: a picked result needs its check confirmed; while that read is pending or failed, keep the form and draft.
  if (form.CheckResult && !previousCheck.value?.next_check && (previousSummaryLoading.value || previousSummaryError.value)) {
    submitError.value = '上一堂的驗收還沒載入，驗收結果無法確認。內容已保留，請稍候再送出或重新開啟評量表。';
    return;
  }
  submitInFlight.value = true;
  submitError.value = '';
  const submissionSnapshot = JSON.parse(JSON.stringify(form));
  if (!submissionSnapshot.ClassSessionID) submissionSnapshot.ClassSessionID = 0;
  // PR 6094: the result grades the check the card showed; the server checks that record. No card: leave any saved result as is.
  // Built apart from submissionSnapshot, which must stay equal to `form` for the unsaved-changes check below.
  const payload = { ...submissionSnapshot };
  if (previousCheck.value?.next_check) Object.assign(payload, { check_of_record_id: previousCheck.value.id, check_text: form.CheckText || previousCheck.value.next_check });
  else delete payload.CheckResult;
  const submissionEpoch = contextEpoch.value;
  const submissionScope = { ..._draftKeyParams() };
  const ownerIsCurrent = () => String(props.userId) === String(submissionScope.teacherId)
    && String(props.branchId) === String(submissionScope.branchId);
  const isCurrent = () => submissionEpoch === contextEpoch.value && showModal.value && ownerIsCurrent();
  const editing = isEditing.value;
  const url = editing ? `/api/v1/learning-records/${submissionSnapshot.id}` : '/api/v1/learning-records';
  try {
    const token = await getToken();
    if (!isCurrent()) return;
    if (!token) throw new Error('登入狀態無法確認');
    const result = await saveLearningRecord({ fetchImpl: fetch, url, token, snapshot: payload });
    if (!isCurrent()) return;
    if (!result.ok) { submitError.value = result.message; return; }
    const savedRecord = result.record;
    // Learning plan (issue 4970, step 5): tick the plan units only after the evaluation is saved; a failure keeps the form (and its text) open.
    const unitSave = await planUnitsRef.value?.save(savedRecord.id);
    if (!isCurrent()) return;
    if (unitSave && !unitSave.ok) {
      form.id = savedRecord.id;
      isEditing.value = true;
      saveDraft();
      submitError.value = `評量已儲存，但「這堂上完的單元」沒有記錄成功：${unitSave.message}。內容已保留，請再按一次送出。`;
      return;
    }
    if (JSON.stringify(form) !== JSON.stringify(submissionSnapshot)) {
      form.id = savedRecord.id;
      isEditing.value = true;
      saveDraft();
      submitError.value = '送出時的內容已儲存；送出後的新修改仍保留，尚未儲存。';
      return;
    }
    const localRecord = buildLocalRecordFromForm(savedRecord);
    _clearDraftFromStorage(submissionScope);
    closeModal({ preserveDraft: false });
    // (#105) 若剛存的評量日期早於預設「近 N 天」視窗，自動解除視窗，
    // 否則 fetchRecords 會把它濾掉 → 老師誤以為「新增評量後列表卻看不到」。
    const savedDate = String(localRecord?.SessionDate || submissionSnapshot.SessionDate || '').slice(0, 10);
    if (shouldLiftDefaultWindowForDate({ savedDate, windowStart: resolvedDefaultWindowStart.value })) {
      defaultWindowDisabled.value = true;
    }
    // issue 3760: after submit, land on 待審核 and clear secondary filters so the
    // filled pending row stays visible; page-level toast (not inside closed modal).
    if (isTeacher.value) {
      teacherFilterTab.value = 'pending';
      teacherPriorityFilter.value = 'all';
      feedbackFilter.value = 'all';
      filters.subject = '';
      downloadToast.value = '已送出，等待主任核准';
      setTimeout(() => { downloadToast.value = ''; }, 3000);
    }
    await fetchRecords();
    if (!ownerIsCurrent()) return;
    if (localRecord?.id) {
      upsertRecordInList(localRecord);
    }
    if (isTeacher.value) {
      await fetchTeacherClasses();
    }
    if (ownerIsCurrent()) trackAdoptionEvent('learning_saved', props.branchId, { role: props.userRole });
  } catch (error) {
    if (isCurrent()) submitError.value = `儲存失敗：${error?.message || '請稍後再試'}；輸入內容已保留。`;
  } finally {
    submitInFlight.value = false;
  }
};

// ── Approve / Reject ──
const approveRecord = async (record) => {
  if (isRollingBack(record)) return;
  if (!confirm('確定要核准此評量嗎？')) return;

  const token = await getToken();
  const res = await fetch(`/api/v1/learning-records/${record.id}/approve`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Authorization': `Bearer ${token}`
    },
    body: JSON.stringify({})
  });

  if (res.ok) {
    trackAdoptionEvent('learning_approved', props.branchId, { role: props.userRole, record_id: record.id });
    fetchRecords();
    fetchStatusCounts();
  } else {
    const err = await res.json().catch(() => ({}));
    alert('核准失敗: ' + (err.message || '未知錯誤'));
  }
};

const rollbackOwner = () => JSON.stringify([props.userId, props.branchId, props.userRole]);
const applyRollbackReviewState = (id, reviewState, editorIsCurrent) => {
  // Replace rows, never mutate an object a newly opened modal may still reference.
  records.value = records.value.map(row => String(row.id) === String(id) ? { ...row, ...reviewState } : row);
  if (editorIsCurrent() && showModal.value && String(form.id) === String(id)
    && String(_activeRecordRef.value?.id) === String(id)) {
    _activeRecordRef.value = { ..._activeRecordRef.value, ...reviewState };
    form.Status = reviewState.Status;
    form.ReviewNote = reviewState.ReviewNote || '';
  }
};
const refreshRollbackQueue = async (ownerIsCurrent) => {
  ++recordsRequestEpoch;
  loadingAll.value = false;
  recordsPagination.value = { ...recordsPagination.value, loading: false };
  ++countsRequestEpoch;
  // Restart page one of the active filters. A removed result shifts OFFSET
  // pages, and an invalidated tab read still needs its complete replacement.
  const results = await Promise.all([fetchRecords(), fetchStatusCounts(ownerIsCurrent)]);
  return results.every(result => result === true) && ownerIsCurrent();
};
const reconcileRollback = async (record) => {
  const owner = rollbackOwner();
  const scopeEpoch = ownerEpoch.value;
  const editorEpoch = contextEpoch.value;
  const ownerIsCurrent = () => owner === rollbackOwner() && scopeEpoch === ownerEpoch.value;
  const token = await getToken();
  if (!token || !ownerIsCurrent()) return false;
  // The existing campus-scoped conflict lookup includes intentionally hidden
  // leave-session pending records. Legacy rows without a session use keyset.
  const params = Number(record.ClassSessionID) > 0
    ? new URLSearchParams({ for_conflict_lookup: '1', class_session_id: String(record.ClassSessionID) })
    : new URLSearchParams({ before_id: String(Number(record.id) + 1), per_page: '1' });
  if (props.branchId) params.set('branch_id', props.branchId);
  if (record.StudentClassID) params.set('student_class_ids', record.StudentClassID);
  const res = await fetch(`/api/v1/learning-records?${params}`, { headers: { Authorization: `Bearer ${token}` } });
  const body = await res.json().catch(() => null);
  const current = body?.data?.find(row => String(row.id) === String(record.id));
  if (!res.ok || !ownerIsCurrent() || !current || current.VoidedAt
    || !['approved', 'pending', 'changes_requested', 'rejected'].includes(current.Status)) return false;
  if (!await refreshRollbackQueue(ownerIsCurrent)) return false;
  const latest = records.value.find(row => String(row.id) === String(record.id)) || current;
  applyRollbackReviewState(record.id, {
    Status: latest.Status, ReviewNote: latest.ReviewNote ?? null,
    ApprovedBy: latest.ApprovedBy ?? null, ApprovedAt: latest.ApprovedAt ?? null,
  }, () => editorEpoch === contextEpoch.value && ownerIsCurrent());
  return true;
};
const { rollbackApproval, isRollingBack, isRollbackPending, rollbackIssue, recheckRollback } = useLearningRecordRollback({
  canRollback: record => canRollbackApproval(record) && !submitInFlight.value,
  getContext: () => JSON.stringify([rollbackOwner(), ownerEpoch.value, contextEpoch.value]),
  getOwner: rollbackOwner,
  getToken,
  reconcile: reconcileRollback,
  onSuccess: async (record, reviewState, editorIsCurrent, requestOwner) => {
    // Refresh current scope after every confirmed success; a foreign modal is never patched.
    if (requestOwner === rollbackOwner()) {
      const editorEpoch = contextEpoch.value, scopeEpoch = ownerEpoch.value;
      const ownerIsCurrent = () => requestOwner === rollbackOwner() && scopeEpoch === ownerEpoch.value;
      applyRollbackReviewState(record.id, reviewState, editorIsCurrent);
      if (!await refreshRollbackQueue(ownerIsCurrent)) throw new Error('refresh incomplete');
      const latest = records.value.find(row => String(row.id) === String(record.id)) || reviewState;
      applyRollbackReviewState(record.id, {
        Status: latest.Status, ReviewNote: latest.ReviewNote ?? null,
        ApprovedBy: latest.ApprovedBy ?? null, ApprovedAt: latest.ApprovedAt ?? null,
      }, () => editorEpoch === contextEpoch.value && ownerIsCurrent());
    } else {
      await Promise.all([fetchRecords(), fetchStatusCounts()]);
    }
  },
});

const isTeacherChangeRefreshing = record => teacherChangesRefreshing.has(String(record.id));

const openChangeTeacherModal = (record, event) => {
  if (!canChangeTeacher(record) || isTeacherChangeRefreshing(record)) return;
  teacherChangeTrigger = event.currentTarget;
  teacherChangeError.value = '';
  teacherChangeForm.record_id = record.id;
  teacherChangeForm.teacher_id = '';
  teacherChangeForm.reason = '';
  teacherChangeForm.student_name = record.student_name || '';
  teacherChangeForm.current_teacher_name = record.teacher_name || '';
  teacherChangeForm.session_date = record.SessionDate || '';
  showChangeTeacherModal.value = true;
};

const closeChangeTeacherModal = () => {
  showChangeTeacherModal.value = false;
  teacherChangeSubmitting.value = false;
  teacherChangeError.value = '';
  teacherChangeForm.record_id = null;
  teacherChangeForm.teacher_id = '';
  teacherChangeForm.reason = '';
  teacherChangeForm.student_name = '';
  teacherChangeForm.current_teacher_name = '';
  teacherChangeForm.session_date = '';
  teacherChangeForm.update_class = false;
};

const requestTeacherChangeClose = (open) => {
  if (!open && !teacherChangeSubmitting.value) closeChangeTeacherModal();
};

const focusTeacherChangeTrigger = (event) => {
  event.preventDefault();
  const target = teacherChangeTrigger?.isConnected ? teacherChangeTrigger : document.getElementById('lr-advanced-filters-toggle');
  target?.focus({ preventScroll: true });
  teacherChangeTrigger = null;
};

const submitTeacherChange = async () => {
  if (!showChangeTeacherModal.value || !teacherChangeForm.record_id || teacherChangeSubmitting.value
      || !isDirectorRole.value || teacherListStatus.value !== 'ready') return;
  if (!teacherChangeForm.teacher_id) {
    teacherChangeError.value = '請選擇新老師。';
    return;
  }

  const recordId = teacherChangeForm.record_id;
  const payload = {
    TeacherID: Number(teacherChangeForm.teacher_id),
    reason: teacherChangeForm.reason || null,
    update_class: teacherChangeForm.update_class,
  };
  if (!teacherOptions.value.some(option => Number(option.value) === payload.TeacherID)) {
    teacherChangeError.value = '請從目前分校的老師清單選擇新老師。';
    return;
  }
  const savedOwnerEpoch = ownerEpoch.value;
  teacherChangeSubmitting.value = true;
  teacherChangeError.value = '';
  try {
    const token = await getToken();
    if (savedOwnerEpoch !== ownerEpoch.value) return;
    if (!token) throw new Error('請重新登入後再更換授課老師。');
    const res = await fetch(`/api/v1/learning-records/${recordId}/teacher`, {
      method: 'PATCH',
      headers: {
        'Content-Type': 'application/json',
        'Authorization': `Bearer ${token}`,
      },
      body: JSON.stringify(payload),
    });

    const saved = await res.json().catch(() => null);
    if (!res.ok) throw new Error(saved?.message || '更新授課老師失敗');
    if (savedOwnerEpoch !== ownerEpoch.value) return;

    const changeKey = String(recordId);
    if (String(saved?.id) === changeKey && records.value.some(row => String(row.id) === changeKey)) {
      upsertRecordInList(saved);
    }
    // Keep this row's change action locked until a read started after the write succeeds.
    teacherChangesRefreshing.set(changeKey, recordsRequestEpoch + 1);
    closeChangeTeacherModal();
    void fetchRecords();
  } catch (error) {
    if (savedOwnerEpoch === ownerEpoch.value) teacherChangeError.value = error?.message || '更新授課老師失敗';
  } finally {
    if (savedOwnerEpoch === ownerEpoch.value) teacherChangeSubmitting.value = false;
  }
};

// ── Helpers ──

// 「已填」僅以授課進度（Progress）是否有內容判定；與表單「授課進度」欄一致。
const hasLearningRecordBody = (record) => {
  if (!record) return false;
  return String(record.Progress || '').trim() !== '';
};

const isOverduePendingRecord = (record) => {
  if (!record) return false;
  const status = String(record.Status || '').toLowerCase();
  if (status !== 'pending' && status !== 'changes_requested') return false;
  const sessionDate = String(record.SessionDate || '').slice(0, 10);
  if (!sessionDate) return false;
  const today = formatLocalDate(new Date());
  return sessionDate < today;
};

const isUrgentTeacherRecord = (record) => (
  isTeacher.value &&
  (isOverduePendingRecord(record)
    || ((String(record.Status || '').toLowerCase() === 'changes_requested') && !hasLearningRecordBody(record)))
);

const cardFillLabel = (record) => fillStatusLabel(hasLearningRecordBody(record), {
  director: isDirectorRole.value,
});

const fillLabelClass = (record) => (hasLearningRecordBody(record) ? 'fill-done' : 'fill-missing');

const cardReviewStatusLabel = (status) => reviewStatusLabel(status, {
  director: isDirectorRole.value,
});

const statusTagClass = (status) => {
  const map = {
    pending: 'pending',
    approved: 'active',
    rejected: 'rejected',
    changes_requested: 'changes-requested'
  };
  return map[status] || '';
};

const canApprove = (record) => {
  if (!isDirectorRole.value) return false;
  return record.Status === 'pending' || record.Status === 'changes_requested';
};

const canRequestChanges = (record) => {
  if (!isDirectorRole.value) return false;
  return record.Status === 'pending';
};

const canRollbackApproval = (record) => {
  if (!isDirectorRole.value) return false;
  return record?.Status === 'approved';
};

const isWriteLockedBeforeSessionStart = (record) => {
  if (!record) return false;
  return !isSessionStarted(record.SessionDate, record.StartTime);
};

const canEdit = (record) => {
  if (isWriteLockedBeforeSessionStart(record)) return false;
  if (isDirectorRole.value) return true;
  if (record.Status === 'approved') return false;
  return true;
};

const canChangeTeacher = (record) => {
  if (!isDirectorRole.value) return false;
  return Boolean(record?.id);
};

const showTimeLockHint = (record) => isWriteLockedBeforeSessionStart(record);

const canDelete = (record) => {
  return isDirectorRole.value;
};

const primaryActionLabel = (record) => {
  if (!record) return '檢視評量';
  return canEdit(record) ? '編輯評量' : '檢視評量';
};

const openRecordAction = (record, trigger) => {
  if (!record) return;
  if (canEdit(record)) {
    editRecord(record);
  } else {
    viewRecord(record);
  }
  if (trigger) editorTrigger = trigger;
};

const findRecordById = (recordId) => {
  const rid = Number(recordId || 0);
  if (!rid) return null;
  return records.value.find((item) => Number(item?.id || 0) === rid) || null;
};

const canEditScheduleEvent = (ev) => {
  if (!ev) return false;
  if (!ev.recordId) return !ev.fillLocked;
  const existing = findRecordById(ev.recordId);
  if (existing) return canEdit(existing);
  if (ev.fillLocked) return false;
  if (isTeacher.value && String(ev.formStatus || '') === 'approved') return false;
  return true;
};

const scheduleActionLabel = (ev) => {
  if (ev?.isSubstituted) return '代課中';
  if (ev?.isLeave) return '已請假';
  if (ev?.isCancelled) return '已取消';
  if (!ev?.recordId) return ev?.fillLocked ? '未開放' : '填評量';
  return canEditScheduleEvent(ev) ? '編輯評量' : '檢視評量';
};

const deleteRecord = async (record) => {
  if (!confirm(deleteRecordConfirmText(record))) return;
  const token = await getToken();
  const res = await fetch(`/api/v1/learning-records/${record.id}`, {
    method: 'DELETE',
    headers: { 'Authorization': `Bearer ${token}` }
  });
  if (res.ok) {
    fetchRecords();
  } else {
    alert('刪除失敗');
  }
};

const batchApproveSelected = async () => {
  const ids = [...selection.keys];
  if (ids.length === 0) return;
  if (!confirm(`確定要批次核准 ${ids.length} 筆評量？`)) return;
  batchOperating.value = true;
  try {
    const token = await getToken();
    const res = await fetch('/api/v1/learning-records/batch-approve', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({ ids, branch_id: props.branchId })
    });
    if (res.ok) {
      const json = await res.json();
      alert(json.message || '批次核准完成');
      exitSelectionMode();
      await fetchRecords();
      fetchStatusCounts();
    } else {
      const err = await res.json().catch(() => ({}));
      alert('批次核准失敗: ' + (err.message || ''));
    }
  } catch (e) { alert('批次核准失敗: ' + e.message); }
  finally { batchOperating.value = false; }
};

const CHANGE_REQUEST_NOTE_LIMIT = 255;
const changeRequest = ref(null);
const changeRequestDraft = ref('');
const changeRequestNote = computed(() => changeRequestDraft.value.trim());
const changeRequestTooLong = computed(() => [...changeRequestNote.value].length > CHANGE_REQUEST_NOTE_LIMIT);
const changeRequestSaving = ref(false);
const changeRequestError = ref('');
const changeRequestDescription = computed(() => {
  const visibility = '評語只有老師看得到。';
  return changeRequest.value?.batch
    ? `此評語會套用到選取的 ${changeRequest.value.ids.length} 筆評量。${visibility}`
    : `請填寫這份評量要修改的地方。${visibility}`;
});
let changeRequestTrigger = null;
const reviewToast = useToast();

function openRequestChanges(event, record = null) {
  if (!isDirectorRole.value || batchOperating.value || changeRequest.value) return;
  if (record && (!canRequestChanges(record) || isRollingBack(record))) return;

  const ids = record ? [record.id] : [...selection.keys];
  if (ids.length === 0) return;
  changeRequestTrigger = event.currentTarget;
  changeRequest.value = { ids, batch: !record };
}

function resetChangeRequest() {
  changeRequest.value = null;
  changeRequestDraft.value = '';
  changeRequestError.value = '';
  changeRequestSaving.value = false;
}

function restoreChangeRequestFocus(event) {
  event.preventDefault();
  const target = changeRequestTrigger?.isConnected
    ? changeRequestTrigger
    : document.getElementById(`lr-review-tab-${reviewTab.value}`);
  target?.focus();
  changeRequestTrigger = null;
}

async function submitChangeRequest() {
  const target = changeRequest.value;
  const note = changeRequestNote.value;
  if (!target || !note || changeRequestTooLong.value || changeRequestSaving.value || !isDirectorRole.value) return;

  const scopeEpoch = ownerEpoch.value;
  const isCurrent = () => changeRequest.value === target && ownerEpoch.value === scopeEpoch;
  const endpoint = target.batch ? 'batch-request-changes' : `${target.ids[0]}/request-changes`;
  const body = target.batch ? { ids: target.ids, ReviewNote: note } : { ReviewNote: note };
  changeRequestSaving.value = true;
  changeRequestError.value = '';
  try {
    const token = await getToken();
    if (!isCurrent()) return;
    if (!token) throw new Error('請重新登入');
    const res = await fetch(`/api/v1/learning-records/${endpoint}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify(body),
    });
    const json = await res.json().catch(() => ({}));
    if (!isCurrent()) return;
    if (!res.ok) throw new Error(json.message || '送出評語失敗，請重試。');
    if (target.batch) exitSelectionMode();
    resetChangeRequest();
    reviewToast.success(target.batch ? json.message || '已標記所選評量需修改' : '已送出主任評語');
    fetchRecords();
    fetchStatusCounts();
  } catch (error) {
    if (isCurrent()) changeRequestError.value = error.message || '送出評語失敗，請重試。';
  } finally {
    if (isCurrent()) changeRequestSaving.value = false;
  }
}

const insertPhrase = (field, phrase) => {
  const current = form[field] || '';
  form[field] = current ? `${current}\n${phrase}` : phrase;
};

const _draftKeyParams = () => draftScope.value || {};

watch(showModal, (visible) => {
  if (!visible) return;
  editorTrigger = document.activeElement;
  contextEpoch.value += 1;
  draftScope.value = { teacherId: props.userId, branchId: props.branchId, classSessionId: form.ClassSessionID };
  submitError.value = '';
}, { flush: 'sync' });

const _draftMeta = () => ({
  studentName: currentStudentName.value,
  subject: form.Subject,
  sessionDate: form.SessionDate,
  startTime: form.StartTime,
  endTime: form.EndTime,
});

const saveDraft = () => {
  if (!showModal.value || forceReadOnly.value) return;
  if (Number(draftScope.value?.classSessionId || 0) !== Number(form.ClassSessionID || 0)) return;
  if (isEditing.value && form.Status === 'approved') return;
  const result = _saveDraftToStorage({
    ..._draftKeyParams(),
    form,
    meta: _draftMeta(),
    planUnitIds: planUnitsRef.value?.draftIds?.() ?? null,
  });
  if (result.saved) {
    const now = new Date();
    draftStatusText.value = `草稿已於 ${String(now.getHours()).padStart(2,'0')}:${String(now.getMinutes()).padStart(2,'0')} 自動儲存`;
    draftSaveError.value = false;
  } else if (result.error === 'quota_exceeded') {
    draftStatusText.value = '儲存空間不足，草稿無法保存';
    draftSaveError.value = true;
  } else if (result.error === 'no_key') {
    draftStatusText.value = '尚未綁定分校與堂次，輸入僅保留在此視窗；請勿切頁。';
    draftSaveError.value = true;
  }
};

const saveDraftThrottled = () => {
  if (!showModal.value || submitInFlight.value) return;
  if (_draftThrottleTimer.value) clearTimeout(_draftThrottleTimer.value);
  _draftThrottleTimer.value = setTimeout(() => {
    saveDraft();
    _draftThrottleTimer.value = null;
  }, 1500);
};

const loadDraft = () => {
  if (Number(_draftKeyParams().classSessionId || 0) !== Number(form.ClassSessionID || 0)) return false;
  const { draft } = _loadDraftFromStorage(_draftKeyParams());
  if (!draft) return false;
  applyDraftToForm(draft, form);
  draftPlanUnitIds.value = Array.isArray(draft._planUnitIds) ? draft._planUnitIds : null;
  const savedDate = new Date(draft._savedAt);
  draftStatusText.value = `已載入草稿（${savedDate.getMonth()+1}/${savedDate.getDate()} ${String(savedDate.getHours()).padStart(2,'0')}:${String(savedDate.getMinutes()).padStart(2,'0')} 儲存）`;
  draftSaveError.value = false;
  return true;
};

const clearDraft = () => {
  _clearDraftFromStorage(_draftKeyParams());
  draftStatusText.value = '';
  draftSaveError.value = false;
};

const refreshDraftList = () => {
  if (!props.userId) { draftList.value = []; return; }
  draftList.value = _listDraftsFromStorage(props.userId, props.branchId);
};

const openDraftPanel = (event) => {
  draftPanelTrigger = event.currentTarget;
  refreshDraftList();
  showDraftPanel.value = true;
};

const restoreDraftPanelTrigger = (event) => {
  event.preventDefault();
  if (draftPanelTrigger?.isConnected) draftPanelTrigger.focus();
  draftPanelTrigger = null;
};

const requestDraftDeletion = (draft, event) => {
  draftDeleteTrigger = event.currentTarget;
  draftToDelete.value = draft;
  showDraftDelete.value = true;
};

const deleteDraftFromList = () => {
  if (!showDraftPanel.value || !draftToDelete.value) return;
  removeDraftByKey(draftToDelete.value.key, { teacherId: props.userId, branchId: props.branchId });
  refreshDraftList();
};

const restoreDraftDeleteTrigger = (event) => {
  event.preventDefault();
  if (showDraftPanel.value) {
    const target = draftDeleteTrigger?.isConnected ? draftDeleteTrigger : draftPanelClose.value?.$el;
    target?.focus();
  }
  draftDeleteTrigger = null;
  draftToDelete.value = null;
};

const formatDraftTime = (ts) => {
  if (!ts) return '';
  const d = new Date(ts);
  return `${d.getMonth()+1}/${d.getDate()} ${String(d.getHours()).padStart(2,'0')}:${String(d.getMinutes()).padStart(2,'0')}`;
};

let markInitialRecordsLoaded;
const initialRecordsReady = new Promise(resolve => { markInitialRecordsLoaded = resolve; });
const targetRecordUnavailable = ref(false);

const findTargetRecord = async (recordId, target, signal, matchesUnbound = () => false) => {
  const recordMatches = row => Number(row.id) === Number(recordId) && !row.VoidedAt
    && (!target?.classSessionId || Number(row.ClassSessionID) === Number(target.classSessionId) || matchesUnbound(row));
  let record = records.value.find(recordMatches);
  if (!record && target?.classSessionId) {
    try {
      const token = await getToken();
      if (token && !signal.aborted) {
        const params = new URLSearchParams({ for_conflict_lookup: '1', class_session_id: String(target.classSessionId) });
        const branch = resolveDeepLinkBranchId({ targetBranchId: target.branchId, currentBranchId: props.branchId });
        if (branch) params.set('branch_id', String(branch));
        const response = await fetch(`/api/v1/learning-records?${params}`, { headers: { Authorization: `Bearer ${token}` }, signal });
        if (response.ok) record = (await response.json()).data?.find(recordMatches);
      }
    } catch {
      // A stale or inaccessible existing assessment must never become a new one.
    }
  }
  return signal.aborted ? undefined : record;
};

const openTargetRecord = async (recordId, target, signal) => {
  const record = await findTargetRecord(recordId, target, signal);
  if (signal.aborted) return;
  if (record) openRecordAction(record);
  else if (target?.classSessionId) targetRecordUnavailable.value = true;
};

/**
 * 從 TeacherHomePage「補填提醒」點進來時，帶有 classSessionId + sessionDate。
 * 自動切到包含該日期的週，並打開對應的填寫 modal。
 * 若 sessionDatesByClassId 尚未載入，由後續 watch 補觸發。
 */
const _pendingTargetSession = ref(null);
const fetchTargetSessionEvent = async ({ classSessionId, sessionDate, branchId } = {}) => {
  const targetId = Number(classSessionId || 0);
  const dateStr = String(sessionDate || '').slice(0, 10);
  if (!targetId || !dateStr) return null;
  try {
    const token = await getToken();
    if (!token) return null;
    // (#54 / #82) 補填提醒可跨分校，且從工作台切換分校未必已生效；用深連結帶入的
    // 目標分校查（退回目前分校），避免「提醒看得到、點進去查無該堂」。
    const lookupBranchId = resolveDeepLinkBranchId({ targetBranchId: branchId, currentBranchId: props.branchId });
    if (!lookupBranchId) return null;
    const { items } = await fetchClassSessions({
      token,
      branchId: lookupBranchId,
      start: dateStr,
      end: dateStr,
      perPage: perfFlags.SESSION_MAX_PER_PAGE,
    });
    const row = (items || []).find((s) => Number(s?.id || 0) === targetId);
    if (!row) return null;
    const recordTeacherId = Number(row.learningRecordTeacherId || 0);
    const teacherId = Number(props.userId || 0);
    const isSubstituted = teacherId > 0 && recordTeacherId > 0 && recordTeacherId !== teacherId;
    const state = resolveLearningSessionState({
      sessionStatus: row.status,
      learningRecordStatus: row.learningRecordStatus,
      learningRecordBodyFilled: row.learningRecordBodyFilled,
      isSubstituted,
      sessionStarted: isSessionStarted(dateStr, row.startTime),
    });
    if (isTeacher.value && state.isCancelled) return { skip: true };
    return {
      key: `target-${targetId}`,
      classSessionId: targetId,
      classId: Number(row?.studentClassId || 0),
      studentId: Number(row?.studentId || 0),
      studentName: row?.studentName || '—',
      subject: row?.subject || row?.subjectName || '?',
      subjectName: row?.subjectName || row?.subject || '?',
      date: dateStr,
      startTime: normalizeTime(row?.startTime) || String(row?.startTime || '').slice(0, 5),
      endTime: normalizeTime(row?.endTime) || String(row?.endTime || '').slice(0, 5),
      timeRange: `${String(row?.startTime || '').slice(0, 5)}~${String(row?.endTime || '').slice(0, 5)}`,
      recordId: state.recordIdAllowed ? (row.learningRecordId || null) : null,
      formStatus: state.formStatus,
      formStatusLabel: state.label,
      fillLocked: state.fillLocked,
      fillLockReason: state.fillLockReason,
      isSubstituted,
      isLeave: state.isLeave,
      isCancelled: state.isCancelled,
      isAbsent: state.isAbsent,
    };
  } catch (e) {
    console.warn('fetchTargetSessionEvent failed', e);
    return null;
  }
};

// A later handoff or leaving the page invalidates any outstanding lookup.
let activeSessionHandoff = null;
const openTargetSession = async (target) => {
  if (target !== activeSessionHandoff?.target) return;
  const { classSessionId, sessionDate, branchId } = target;
  if (!classSessionId || !sessionDate) return;
  const dateStr = String(sessionDate).slice(0, 10);

  // 計算目標日期在哪一週（相對於本週 Monday）
  const sessionDateObj = new Date(dateStr + 'T00:00:00');
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const dow = today.getDay();
  const mondayOffset = dow === 0 ? -6 : 1 - dow;
  const thisMonday = new Date(today);
  thisMonday.setDate(today.getDate() + mondayOffset);
  thisMonday.setHours(0, 0, 0, 0);
  const diffDays = Math.round((sessionDateObj.getTime() - thisMonday.getTime()) / 86400000);
  weekOffset.value = Math.floor(diffDays / 7);
  scheduleView.value = 'week';

  // 找到對應的 event 並直接開 modal
  const dayEvents = buildEvents([dateStr]);
  const targetEv = dayEvents.find(ev => ev.classSessionId === Number(classSessionId));
  if (targetEv) {
    openFromScheduleMaybe(targetEv, activeSessionHandoff);
    _pendingTargetSession.value = null;
  } else {
    const fetchedEvent = await fetchTargetSessionEvent({ classSessionId, sessionDate: dateStr, branchId });
    if (target !== activeSessionHandoff?.target) return;
    if (fetchedEvent?.skip) {
      _pendingTargetSession.value = null;
      return;
    }
    if (fetchedEvent) {
      openFromScheduleMaybe(fetchedEvent, activeSessionHandoff);
      _pendingTargetSession.value = null;
      return;
    }
    // sessionDatesByClassId 可能還沒載入，先暫存等資料到齊後觸發（保留目標分校）
    _pendingTargetSession.value = target;
  }
};

const onStartTimeChange = () => {
  if (form.StartTime) {
    const [h, m] = form.StartTime.split(':').map(Number);
    const endH = (h + 2) % 24;
    form.EndTime = `${endH.toString().padStart(2, '0')}:${m.toString().padStart(2, '0')}`;
  }
};

watch(
  () => [form.StudentID, form.SessionDate, form.Subject, form.TeacherID],
  () => {
    if (!showModal.value || isEditing.value || forceReadOnly.value) return;
    if (isTeacher.value) {
      if (!form.StudentID) return;
      if (_openedFromScheduleSession.value === -1) {
        _openedFromScheduleSession.value = 0;
        return;
      }
      applyTeacherFormDefaults({ studentId: form.StudentID, preserveStudent: true });
      return;
    }
    if (isDirectorRole.value) {
      formTimesFromBinding.value = false;
      nextTick(() => syncFormTimesFromCourseSchedule());
    }
  }
);

watch(
  () => [teacherClassList.value.length, Object.keys(sessionDatesByClassId.value || {}).length],
  () => {
    if (!showModal.value || !isTeacher.value || isEditing.value || forceReadOnly.value) return;
    applyTeacherFormDefaults({ studentId: form.StudentID, preserveStudent: true });
  }
);

watch(
  () => [courseList.value.length, Object.keys(directorSessionsByClassId.value || {}).join(',')],
  () => {
    if (!showModal.value || !isDirectorRole.value || isEditing.value || forceReadOnly.value) return;
    syncFormTimesFromCourseSchedule();
  }
);

watch(
  () => [form.Progress, form.NextHomework, form.NextWeekTestScope, form.Comment, form.HomeworkStatus, form.QuizScore, form.Performance, form.StuckPoints, form.Remedy, form.NextCheck, form.CheckResult, form.CheckOfRecordID],
  () => { saveDraftThrottled(); },
  { deep: false }
);

watch([() => props.targetRecordId, () => props.targetSession], async ([recordId, target], _, onCleanup) => {
  targetRecordUnavailable.value = false;
  if (!recordId && !target?.classSessionId) return;
  const controller = new AbortController();
  const invalidate = () => {
    controller.abort();
    activeSessionHandoff = null;
    _pendingTargetSession.value = null;
    targetRecordUnavailable.value = false;
  };
  const stopOwnerWatch = watch(ownerEpoch, invalidate, { flush: 'sync' });
  onCleanup(() => {
    stopOwnerWatch();
    invalidate();
  });
  await initialRecordsReady;
  if (controller.signal.aborted) return;
  if (recordId) {
    void openTargetRecord(recordId, target, controller.signal);
  } else {
    activeSessionHandoff = { target, signal: controller.signal };
    void openTargetSession(target);
  }
}, { immediate: true, flush: 'post' });

/**
 * 從「家長回饋待看」CTA 導入時，把資料集放到最大並切到未讀回饋，確保有回饋的紀錄一定被載入並列出。
 * 因 badge 計數（server 通知）與列表載入 pipeline 不同，預設待審分頁 + 90 天視窗會把回饋紀錄濾掉。(#138)
 */
// 切換家長回饋篩選時改走伺服器端重新抓取（feedback 已是 server 篩選參數，#138/#139）。
// applyFeedbackFocus 內部自行抓取，故以此旗標避免重複請求。
let _suppressFeedbackRefetch = false;
let _suppressWindowRefetch = false;
watch(feedbackFilter, (val) => {
  if (val !== 'unread' && recentlyReadFeedbackIds.value.size > 0) {
    recentlyReadFeedbackIds.value = new Set();
  }
  if (_suppressFeedbackRefetch) return;
  const next = feedbackFilterTransition(val, { isTeacher: isTeacher.value });
  // Suppress same-flush refetch from watch([reviewTab, resolvedDefaultWindowStart]) so feedback switches fire exactly one fetchRecords().
  _suppressWindowRefetch = true;
  if (next.widenToAll) {
    defaultWindowDisabled.value = next.liftWindow;
    onlyUnfilled.value = next.onlyUnfilled;
    if (isTeacher.value) {
      teacherFilterTab.value = next.teacherFilterTab;
      teacherPriorityFilter.value = next.teacherPriorityFilter;
    } else {
      reviewTab.value = next.reviewTab;
    }
  }
  fetchRecords();
  nextTick(() => { _suppressWindowRefetch = false; });
});

async function applyFeedbackFocus() {
  const s = feedbackFocusState({ isTeacher: isTeacher.value });
  _suppressFeedbackRefetch = true;
  try {
    pageMode.value = s.pageMode || 'parent_messages';
    onlyUnfilled.value = s.onlyUnfilled;
    defaultWindowDisabled.value = s.liftWindow;
    showMoreFilters.value = pageMode.value === 'records';
    if (isTeacher.value) {
      teacherFilterTab.value = s.teacherFilterTab;
      teacherPriorityFilter.value = 'all';
    } else {
      reviewTab.value = s.reviewTab;
    }
    feedbackFilter.value = s.feedbackFilter; // awaiting_reply
    await fetchRecords();
    // 若尚無待回覆，退回「全部留言」讓使用者仍看得到歷史。
    if (feedbackFilter.value === 'awaiting_reply' && (records.value || []).length === 0) {
      feedbackFilter.value = 'has';
      await fetchRecords();
    }
  } finally {
    _suppressFeedbackRefetch = false;
  }
  nextTick(() => {
    const el = document.querySelector('.lr-filters-bar');
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
}

const learningModeTab = (active) => [
  ...pageTabs.tab(active),
  'tw:flex-none tw:rounded-none tw:data-[state=active]:bg-transparent tw:data-[state=active]:shadow-none tw:dark:data-[state=active]:bg-transparent tw:dark:data-[state=active]:border-current tw:motion-reduce:transition-none',
];

function focusOtherLearningMode(event) {
  event.currentTarget.querySelector('[role="tab"][aria-selected="false"]')?.focus();
}

function setPageMode(mode) {
  fillRateAttendance.value = false;
  pageMode.value = mode === 'parent_messages' ? 'parent_messages' : 'records';
  if (pageMode.value === 'parent_messages') {
    defaultWindowDisabled.value = true;
    feedbackFilter.value = 'awaiting_reply';
    if (isTeacher.value) {
      teacherFilterTab.value = 'all';
      teacherPriorityFilter.value = 'all';
    } else {
      reviewTab.value = 'all';
    }
    onlyUnfilled.value = false;
  } else {
    feedbackFilter.value = 'all';
    defaultWindowDisabled.value = false;
  }
  fetchRecords();
}

watch(() => props.feedbackFocusToken, (t) => {
  if (t) nextTick(() => applyFeedbackFocus());
});

// 當 sessionDatesByClassId 載入完成後，消化未完成的 pending target
watch(
  () => Object.keys(sessionDatesByClassId.value || {}).length,
  () => {
    const pending = _pendingTargetSession.value;
    if (pending?.classSessionId) {
      openTargetSession(pending);
    }
  }
);

// ── Fetch Courses (for bulk backfill) ──
const fetchCourses = async () => {
  try {
    const token = await getToken();
    if (!token || !props.branchId) return;
    const res = await fetch(`/api/v1/student-classes?branch_id=${props.branchId}&per_page=200`, {
      headers: { 'Authorization': `Bearer ${token}`, 'Accept': 'application/json' }
    });
    if (res.ok) {
      const json = await res.json();
      const rows = json.data || json || [];
      courseList.value = rows;
      if (isDirectorRole.value) {
        await fetchDirectorSessionsForCourses(rows);
      }
    }
  } catch (e) { console.error('fetchCourses', e); }
};

// ── Bulk Backfill ──
const _dayLabel = (d) => ['', '一', '二', '三', '四', '五', '六', '日'][d] || '';

const openBulkBackfill = () => {
  bulkForm.studentId = '';
  bulkForm.courseId = '';
  bulkCourseOptions.value = [];
  bulkDateList.value = [];
  bulkSelectedDates.value = [];
  bulkExistingDates.value = [];
  fetchCourses();
  showBulkModal.value = true;
};

watch(() => bulkForm.studentId, (sid) => {
  bulkForm.courseId = '';
  bulkDateList.value = [];
  bulkSelectedDates.value = [];
  if (!sid) { bulkCourseOptions.value = []; return; }
  bulkCourseOptions.value = courseList.value
    .filter(c => String(c.student_id) === String(sid))
    .map(c => ({
      id: c.id,
      subject: c.subject || '未知',
      days_label: (c.days_of_week || (c.day_of_week ? [c.day_of_week] : [])).map(d => '週' + _dayLabel(d)).join('') || '',
      start_time: c.start_time || '',
      days_of_week: c.days_of_week || (c.day_of_week ? [c.day_of_week] : []),
      first_class_date: c.first_class_date,
      sessions_purchased: c.sessions_purchased,
      teacher_id: c.teacher_id
    }));
});

const loadBulkCourseDates = async () => {
  const cid = bulkForm.courseId;
  if (!cid) { bulkDateList.value = []; return; }
  bulkDatesLoading.value = true;
  try {
    const course = bulkCourseOptions.value.find(c => String(c.id) === String(cid));
    if (!course) return;
    const token = await getToken();
    const now = new Date();
    const rangeStart = new Date(now.getFullYear(), now.getMonth() - 2, 1);
    const rangeEnd = new Date(now.getFullYear(), now.getMonth() + 2, 0);
    const start = `${rangeStart.getFullYear()}-${String(rangeStart.getMonth() + 1).padStart(2, '0')}-01`;
    const end = `${rangeEnd.getFullYear()}-${String(rangeEnd.getMonth() + 1).padStart(2, '0')}-${String(rangeEnd.getDate()).padStart(2, '0')}`;

    const coursePayload = {
      id: Number(course.id),
      first_class_date: course.first_class_date || null,
      sessions_purchased: Number(course.sessions_purchased ?? 0) || 0,
      days_of_week: Array.isArray(course.days_of_week) ? course.days_of_week : [],
    };

    const [{ byClass: datesByClass }, { byClass: sessionsByClass }] = await Promise.all([
      fetchSessionDates({
        token,
        branchId: props.branchId,
        rangeStart: start,
        rangeEnd: end,
        courses: [coursePayload],
      }),
      fetchClassSessions({
        token,
        branchId: props.branchId,
        studentClassId: course.id,
        perPage: 2000,
      }),
    ]);

    const dateViewModels = datesByClass?.[String(course.id)] || [];
    const effectiveDates = sessionDatesFromViewModels(dateViewModels);
    const sessions = materializedSessionsOnly(sessionsByClass?.[String(course.id)] || []);
    const effectiveSessions = sessions.filter((s) => {
      const status = String(s?.status || '').toLowerCase();
      return status !== 'cancelled' && status !== 'leave';
    });
    const allDates = effectiveDates.length > 0
      ? [...new Set(effectiveDates)]
      : sessionDatesFromViewModels(effectiveSessions);
    const today = localTodayYmd();
    bulkDateList.value = allDates.filter(d => d <= today).sort();
    bulkExistingDates.value = effectiveSessions
      .filter((s) => String(s?.learningRecordStatus || '') === 'approved')
      .map((s) => String(s?.date || '').slice(0, 10))
      .filter(Boolean);
    bulkSelectedDates.value = bulkDateList.value.filter(d => !bulkExistingDates.value.includes(d));
  } catch (e) { console.error(e); }
  finally { bulkDatesLoading.value = false; }
};

const toggleSelectAllDates = () => {
  const selectable = bulkDateList.value.filter(d => !bulkExistingDates.value.includes(d));
  bulkSelectedDates.value = bulkSelectedDates.value.length === selectable.length ? [] : [...selectable];
};

const submitBulkBackfill = async () => {
  const course = bulkCourseOptions.value.find(c => String(c.id) === String(bulkForm.courseId));
  if (!course || bulkSelectedDates.value.length === 0) return;
  bulkSubmitting.value = true;
  try {
    const token = await getToken();
    const res = await fetch('/api/v1/learning-records/bulk-backdoor-approve', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({
        StudentClassID: course.id,
        TeacherID: course.teacher_id,
        session_dates: bulkSelectedDates.value,
        auto_project_future: true
      })
    });
    const json = await res.json();
    alert(json.message || '補登完成');
    showBulkModal.value = false;
    fetchRecords();
  } catch (e) { alert('補登失敗: ' + e.message); }
  finally { bulkSubmitting.value = false; }
};

const ensurePastRecords = async () => {
  try {
    if (!isDirectorRole.value || openedForStudent) return 0;
    const token = await getToken();
    if (!token || !props.branchId) return 0;
    const res = await fetch('/api/v1/learning-records/ensure-past', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': `Bearer ${token}` },
      body: JSON.stringify({ branch_id: props.branchId })
    });
    if (!res.ok) return 0;
    const json = await res.json().catch(() => ({}));
    return Number(json.created || 0);
  } catch (e) {
    return 0;
  }
};

// ── Export ──
const showExportModal = ref(false);
const exportTrigger = shallowRef(null);
const openExportModal = (event) => {
  exportTrigger.value = event.currentTarget;
  showExportModal.value = true;
};

// ── Init ──
onMounted(async () => {
  updateViewportMode();
  window.addEventListener('resize', updateViewportMode);
  if (window.innerWidth <= 640) scheduleView.value = 'today';
  if (hasActiveFilters.value) showAdvancedFilters.value = true;
  if (props.userId && props.branchId) pruneOldDrafts(props.userId, props.branchId);

  // Pull backend perf_flags (lr_default_window_days 等) before first fetch so that
  // _buildRecordsParams injects the authoritative window in the initial request.
  await perf.trackAsync('loadRemoteFlags', () => loadRemoteFlags().catch(() => {}));

  const recordsPromise = perf.trackAsync('fetchRecords', () => fetchRecords());
  // ensure-past used to run first and block TTI (~5s campus-wide N+1). List first;
  // refresh only if the backfill actually created rows.
  const ensurePastPromise = perf.trackAsync('ensurePastRecords', () => ensurePastRecords())
    .then((created) => {
      if (Number(created) > 0) return fetchRecords();
      return null;
    })
    .catch(() => null);

  await recordsPromise;
  markInitialRecordsLoaded();

  // Secondary data: fire in parallel, don't block TTI except cheap filter lists.
  const secondaryLoads = [
    perf.trackAsync('fetchTeachers', () => fetchTeachers()),
    perf.trackAsync('fetchSubjects', () => fetchSubjects()),
    perf.trackAsync('fetchStudents', () => fetchStudents()),
  ];
  if (isDirectorRole.value && !isTeacher.value) {
    secondaryLoads.push(perf.trackAsync('fetchStatusCounts', () => fetchStatusCounts()));
  }
  if (isTeacher.value) {
    secondaryLoads.push(perf.trackAsync('fetchTeacherClasses', () => fetchTeacherClasses()));
  }
  await Promise.all(secondaryLoads);

  if (isTeacher.value) refreshDraftList();

  const tti = perf.markTTI();
  perf.flushReport();
  if (tti > 3000) {
    console.warn(`[perf] LearningRecordsPage TTI=${tti}ms — exceeds 3s target`);
  }

  // Director schedule widget + bulk backfill: not needed before first paint.
  if (props.branchId && isDirectorRole.value) {
    perf.trackAsync('fetchCourses', () => fetchCourses()).catch(() => {});
  }
  ensurePastPromise.catch(() => {});

  // 首次掛載即帶有回饋 focus（從其他頁點 CTA 切過來）→ 套用回饋篩選。(#138)
  // App keeps the feedback-focus token after a past 家長回饋 jump; a 學習日誌 entry for one student wins over it (Codex r4430425687).
  // A student entry or a 未填 target wins over a 家長回饋 focus token left in App (Codex r4430425687, PR 5774 P2).
  if (props.feedbackFocusToken && !openedForStudent && !unfilledTarget) nextTick(() => applyFeedbackFocus());
});

onBeforeUnmount(() => {
  teacherScheduleRequest += 1;
  scheduleOpenController?.abort();
  resetChangeRequest();
  closeModal();
  window.removeEventListener('resize', updateViewportMode);
});

watch(() => [props.userId, props.branchId, props.userRole], () => {
  showExportModal.value = false;
  clearHistoryStudent();
  clearTargetStudentClasses(false);
  filters.student_name = '';
  filters.teacher_name = '';
  records.value = [];
  recordsPagination.value = { currentPage: 1, lastPage: 1, total: 0, loading: false };
  recordsLoadError.value = '';
  recordsSettled.value = false;
  loadingAll.value = false;
  serverStatusCounts.value = null;
  selection.clear();
  selectionMode.value = false;
  feedbackPreviewOpen.value.clear();
  openGroupKeys.value.clear();
  seenGroupKeys.clear();
  ownerEpoch.value += 1;
  contextEpoch.value += 1;
  teacherChangesRefreshing.clear();
  teacherList.value = [];
  teacherListStatus.value = 'loading';
  teacherSchedule.value = null;
  teacherScheduleError.value = false;
  teacherScheduleLoading.value = isTeacher.value;
}, { flush: 'sync' });

watch(() => [props.userId, props.branchId, props.userRole], () => {
  closeModal();
  _clearForm();
  showDraftDelete.value = false;
  showDraftPanel.value = false;
  closeDirectorNoteModal();
  closeChangeTeacherModal();
  resetChangeRequest();
  refreshDraftList();
  fetchRecords();
  fetchTeachers();
  fetchSubjects();
  fetchCourses();
  fetchStudents();
  fetchStatusCounts();
  if (isTeacher.value) fetchTeacherClasses();
});

/**
 * 當 reviewTab / teacherFilterTab 切換導致預設時間窗口生效狀態改變（pending↔其他），
 * 自動重抓記錄以確保資料集與 tab 語意一致（Jira Kanban：未完成工作永不受窗口限制）。
 * 以 resolvedDefaultWindowStart 字串值為追蹤源，只在值真正變動時觸發。
 */
watch([reviewTab, resolvedDefaultWindowStart], ([rt, win], [prt, pwin]) => {
  if (_suppressWindowRefetch) return;
  if (rt === prt && win === pwin) return;
  // 主任切換審核分頁（status 改走 server 篩選）或窗口狀態變化時，重抓列表。
  // 監聽陣列在同一 tick 多源變動只觸發一次，避免重複請求。初始 fetch 由 onMounted 處理。
  fetchRecords();
});
</script>

<style scoped>

/* ── Review / Filter Tabs ── */


.lr-tab-count {
  font-size: 11px;
  padding: 1px 6px;
  border-radius: 10px;
  background: rgba(0,0,0,0.08);
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.lr-tab-count.warn {
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
}

.lr-tab-count.ok {
  background: var(--ds-success-wash);
  color: var(--ds-success);
}

.lr-tab-hint {
  margin-top: 8px;
  font-size: 12px;
  color: var(--ds-ink-mute);
}

.lr-filters-bar {
  margin-bottom: 12px;
  padding: 12px 16px;
  border-bottom: 1px solid var(--ds-hairline);
}

.lr-parent-feedback-box--reply-mode {
  outline: 2px solid var(--ds-primary);
  outline-offset: 2px;
}

.lr-filters-quick {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.lr-filters-panel {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px solid var(--ds-hairline);
}

.lr-filter-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.lr-feedback-filter-label {
  font-size: var(--tpl-text-caption);
  font-weight: 600;
  color: var(--ds-ink-secondary);
}

@media (max-width: 640px) {
  .lr-feedback-filter-label {
    flex-basis: 100%;
  }
}

.lr-target-scope-chip {
  min-height: 44px;
  overflow-wrap: anywhere;
  text-align: start;
  padding-block: 8px;
}

.lr-toolbar-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 14px;
  margin-top: 8px;
}

/* ── Template Phrases ── */
.lr-phrase-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;
}

.lr-phrase-btn:hover {
  background: var(--ds-primary-wash);
  border-color: var(--ds-primary-soft);
  color: var(--ds-primary-text);
}

.lr-phrase-toggle {
  border-style: dashed;
  color: var(--ds-primary-text);
  background: var(--ds-primary-wash);
}

/* ── Approved Note ── */
.lr-approved-note {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 14px;
  background: var(--ds-success-wash);
  border-radius: 8px;
  font-size: 13px;
  color: var(--ds-success);
  margin-bottom: 12px;
}

.lr-approved-badge {
  font-weight: 700;
  white-space: nowrap;
}

.teacher-flow-guide {
  margin-bottom: 12px;
  padding: 12px 16px;
  border: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas-soft);
}

.teacher-flow-guide__title {
  font-size: 13px;
  font-weight: 700;
  color: var(--ds-ink-mute);
  margin-bottom: 8px;
}

.teacher-flow-guide__steps {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 8px;
}

.teacher-flow-guide__steps span {
  font-size: 12px;
  color: var(--ds-ink);
  background: var(--ds-canvas);
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  padding: 8px 10px;
}

.lr-teacher-entry {
  margin-bottom: 16px;
  padding: 16px 20px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  border: 1px solid color-mix(in srgb, var(--ds-warning) 40%, var(--ds-hairline));
  background: var(--ds-warning-wash);
}

.lr-teacher-entry h3 {
  margin: 0 0 4px;
  font-size: 15px;
}

.lr-teacher-entry p {
  margin: 0;
  color: var(--text-light);
  font-size: 13px;
}

.lr-teacher-entry__text {
  flex: 1;
}

.lr-readonly-field {
  width: 100%;
  min-height: 40px;
  padding: 10px 12px;
  border: 1px solid var(--border);
  border-radius: 8px;
  background: var(--ds-canvas-soft);
  color: var(--text);
  font-size: var(--tpl-text-body);
  overflow-wrap: anywhere;
  display: flex;
  align-items: center;
}

/* ── Table ── */
.lr-view-toolbar {
  display: flex;
  justify-content: flex-start;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  margin: 10px 0;
}

.lr-view-toolbar__label {
  font-size: 12px;
  color: var(--muted);
  font-weight: 700;
}

.lr-view-toggle {
  display: inline-flex;
  padding: 3px;
  border: 1px solid var(--border);
  border-radius: 999px;
  background: var(--card-bg);
}

.lr-view-btn {
  border: 0;
  background: transparent;
  color: var(--muted);
  border-radius: 999px;
  padding: 7px 12px;
  min-height: 36px;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  cursor: pointer;
  font-weight: 700;
}

.lr-view-btn .material-symbols-outlined {
  font-size: 17px;
}

.lr-view-btn.active {
  background: var(--primary);
  color: var(--ds-canvas);
  box-shadow: 0 2px 8px rgba(59, 130, 246, .22);
}

.lr-error-state {
  display: grid;
  justify-items: center;
  gap: 8px;
  padding: 48px 20px;
  color: var(--ds-ink-secondary);
  text-align: center;
}

.lr-error-state .material-symbols-outlined {
  color: var(--ds-danger);
  font-size: 32px;
}

.lr-error-state strong {
  color: var(--ds-ink);
  font-size: 16px;
}

.lr-error-state p {
  margin: 0;
  color: var(--ds-ink-mute);
  font-size: 13px;
}

.lr-table-card {
  padding: 0;
  overflow: hidden;
}

.lr-record-skeleton-grid,
.lr-card-view {
  padding: 14px;
}

.lr-record-skeleton-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 12px;
}

.lr-record-skeleton-card {
  border: 1px solid var(--border);
  border-radius: 16px;
  padding: 16px;
  background: var(--card-bg);
}

.lr-skel-line {
  height: 12px;
  margin-top: 12px;
  border-radius: 999px;
  background: linear-gradient(90deg, var(--ds-canvas-soft) 25%, var(--ds-canvas-soft) 37%, var(--ds-canvas-soft) 63%);
  background-size: 400% 100%;
  animation: lr-skeleton-shimmer 1.2s ease-in-out infinite;
}

.lr-skel-title { height: 18px; margin-top: 0; width: 70%; }
.lr-skel-line.short { width: 45%; }

@keyframes lr-skeleton-shimmer {
  0% { background-position: 100% 0; }
  100% { background-position: 0 0; }
}

.lr-card-view {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.lr-card-student-head {
  display: grid;
  grid-template-columns: minmax(0, max-content) auto;
  align-items: center;
  justify-content: start;
  gap: 10px;
  margin-bottom: 10px;
}

.lr-card-student-filter,
.lr-card-student-name {
  min-width: 0;
  text-align: start;
  overflow-wrap: anywhere;
}

.lr-card-student-name {
  white-space: normal;
}

.lr-card-student-filter {
  max-width: 100%;
}

.lr-card-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: 12px;
}

.lr-record-card {
  border: 1px solid var(--border);
  border-radius: 16px;
  padding: 16px;
  background: var(--card-bg);
  box-shadow: 0 1px 2px rgba(15, 23, 42, .06);
  cursor: pointer;
  transition: transform .16s ease, box-shadow .16s ease, border-color .16s ease;
}
.lr-record-card.is-selected {
  border-color: var(--ds-primary);
  background: var(--ds-primary-wash);
}

.lr-record-card:hover {
  transform: translateY(-2px);
  border-color: rgba(59, 130, 246, .35);
  box-shadow: 0 12px 26px rgba(15, 23, 42, .1);
}

.lr-record-card.is-unread {
  border-color: var(--ds-warning);
  box-shadow: 0 8px 20px rgba(249, 115, 22, .12);
}

.lr-record-card__top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
}

.lr-record-card__title-row {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  min-width: 0;
}

.lr-record-card__identity {
  min-width: 0;
  overflow-wrap: anywhere;
}

.lr-record-card__top > .status-tag {
  flex-shrink: 0;
}

.lr-record-card__selection {
  display: grid;
  place-items: center;
  flex: 0 0 44px;
  min-height: 44px;
  cursor: pointer;
}

.lr-record-card__select {
  width: 18px;
  height: 18px;
}


.lr-record-card__student {
  font-size: var(--tpl-text-body);
  font-weight: 800;
  color: var(--text);
}

.lr-record-card__meta,
.lr-record-card__time,
.lr-record-card__teacher {
  color: var(--muted);
  font-size: var(--tpl-text-caption);
  overflow-wrap: anywhere;
}

.lr-contract-id {
  display: inline-block;
  margin-left: 5px;
  font-size: 11px;
  color: var(--ds-hairline);
  font-family: ui-monospace, 'SF Mono', monospace;
  letter-spacing: 0;
}

.lr-record-card__time {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 5px;
  margin-top: 10px;
}

.lr-record-card__time .material-symbols-outlined {
  font-size: 16px;
}

.lr-record-card__chips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 12px;
}

.lr-record-card__chips .lr-parent-feedback-chip {
  min-height: 44px;
  font-size: var(--tpl-text-caption);
}

.lr-page:not(.lr-page--teacher) .lr-record-card .status-tag,
.lr-page:not(.lr-page--teacher) .lr-record-card .fill-badge,
.lr-page:not(.lr-page--teacher) .lr-table-scroll .status-tag,
.lr-page:not(.lr-page--teacher) .lr-table-scroll .fill-badge {
  font-size: 13px;
  font-weight: 700;
}

.lr-record-card__actions {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 14px;
}

.lr-record-card__action-status {
  width: 100%;
  margin: 0;
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-caption);
  overflow-wrap: anywhere;
}

.lr-groups {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 10px;
}
.lr-load-more {
  display: flex;
  justify-content: center;
  padding: 12px 10px 16px;
}
.lr-load-more button {
  min-width: 200px;
}

/* AtDisclosureCard: head/body round their own corners; no overflow clip, so the stacked edges show. */
.lr-group {
  border: 1px solid var(--border);
  border-radius: 10px;
  background: var(--card-bg);
}

.lr-group :deep(.at-disclosure__head) {
  background: var(--ds-canvas-soft);
}

.lr-group-title {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.lr-group-student {
  font-weight: 700;
  font-size: 14px;
}

.lr-group-student-btn {
  background: none;
  border: none;
  padding: 2px 6px;
  margin-left: -6px;
  font: inherit;
  font-weight: 700;
  color: inherit;
  cursor: pointer;
  border-radius: 6px;
  transition: background 0.15s, color 0.15s;
}
.lr-group-student-btn:hover {
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  text-decoration: underline;
}

.lr-group-count {
  display: inline-flex;
  align-items: center;
  border-radius: 999px;
  padding: 2px 8px;
  font-size: 12px;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink);
}

.lr-group-pending {
  display: inline-flex;
  align-items: center;
  border-radius: 999px;
  padding: 2px 8px;
  font-size: 12px;
  background: var(--ds-warning-wash);
  color: var(--ds-danger);
}

.lr-group-unfilled {
  display: inline-flex;
  align-items: center;
  border-radius: 999px;
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 600;
  background: var(--ds-warning-wash);
  color: var(--ds-primary-text);
}

.lr-group-hint {
  font-size: 12px;
  color: var(--text-light);
}

.lr-group-date-range {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border-radius: 999px;
  padding: 2px 10px;
  font-size: 12px;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  font-variant-numeric: tabular-nums;
}
.lr-group-date-range-label {
  font-size: 11px;
  opacity: 0.7;
}

/* ── Subject Subgroup (FR-004) ── */
.lr-subject-subgroups {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 10px 12px 14px;
  background: var(--card-bg);
}
.lr-subject-subgroup {
  border: 1px solid var(--border);
  border-radius: 8px;
  overflow: hidden;
  background: var(--card-bg);
}
.lr-subject-header {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  background: var(--ds-canvas-soft);
  border-bottom: 1px solid var(--border);
  flex-wrap: wrap;
}
.lr-subject-name {
  font-size: 13px;
  font-weight: 600;
  color: var(--ds-ink);
  flex: 0 1 auto;
  min-width: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.lr-subject-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 24px;
  padding: 1px 8px;
  font-size: 11px;
  font-weight: 700;
  border-radius: 999px;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink);
  font-variant-numeric: tabular-nums;
}
.lr-subject-uncategorized .lr-subject-header {
  background: var(--ds-warning-wash);
}
.lr-subject-uncategorized .lr-subject-name {
  color: var(--ds-danger);
  font-style: italic;
}

/* ── Status distribution chips inside subject sub-header ── */
.lr-status-chips {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex: 1 1 auto;
  flex-wrap: wrap;
  min-width: 0;
}
.lr-status-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  line-height: 1.6;
  font-variant-numeric: tabular-nums;
  border: 1px solid transparent;
  transition: opacity 0.15s, background 0.15s;
  white-space: nowrap;
}
.lr-status-chip .lr-chip-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  flex-shrink: 0;
}
.lr-status-chip.chip-approved {
  background: var(--ds-success-wash);
  color: var(--ds-success);
  border-color: var(--ds-success-wash);
}
.lr-status-chip.chip-approved .lr-chip-dot {
  background: var(--ds-success);
}
.lr-status-chip.chip-pending {
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
  border-color: var(--ds-warning);
}
.lr-status-chip.chip-pending .lr-chip-dot {
  background: var(--ds-warning);
}
.lr-status-chip.chip-changes {
  background: var(--ds-warning-wash);
  color: var(--ds-danger);
  border-color: var(--ds-warning-wash);
}
.lr-status-chip.chip-changes .lr-chip-dot {
  background: var(--ds-warning);
}
.lr-status-chip.chip-rejected {
  background: var(--ds-danger-wash);
  color: var(--ds-danger);
  border-color: var(--ds-danger-wash);
}
.lr-status-chip.chip-rejected .lr-chip-dot {
  background: var(--ds-danger);
}
/* 狀態不在目前 tab 範圍內 → 淡化，但仍可見（Gmail 模式） */
.lr-status-chip.chip-muted {
  opacity: 0.55;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  border-color: var(--ds-canvas-soft);
}
.lr-status-chip.chip-muted .lr-chip-dot {
  background: var(--ds-ink-mute);
}

.lr-subject-show-all {
  margin-left: auto;
  padding: 4px 10px;
  background: var(--ds-canvas);
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 999px;
  color: var(--ds-ink-mute);
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  transition: background 0.15s, border-color 0.15s;
  white-space: nowrap;
}
.lr-subject-show-all:hover {
  background: var(--ds-canvas-soft);
  border-color: var(--ds-ink-mute);
}

/* ── Top-level "hidden by tab" info banner (GitHub Issues / Notion pattern) ── */
.lr-tab-filter-banner {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
  padding: 10px 14px;
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-warning);
  border-radius: 8px;
  font-size: 13px;
  color: var(--ds-warning);
  line-height: 1.4;
}
.lr-tab-filter-banner__icon {
  flex-shrink: 0;
  color: var(--ds-warning);
}
.lr-tab-filter-banner__text {
  flex: 1 1 auto;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.lr-tab-filter-banner__text strong {
  color: var(--ds-warning);
  font-variant-numeric: tabular-nums;
}
.lr-tab-filter-banner__sep {
  color: var(--ds-warning);
  opacity: 0.6;
}
.lr-tab-filter-banner__cta {
  flex-shrink: 0;
  padding: 6px 14px;
  background: var(--ds-warning);
  border: none;
  border-radius: 6px;
  color: var(--ds-canvas);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: background 0.15s;
}
.lr-tab-filter-banner__cta:hover {
  background: var(--ds-warning);
}

@media (max-width: 640px) {
  .lr-tab-filter-banner {
    flex-direction: column;
    align-items: flex-start;
  }
  .lr-tab-filter-banner__cta {
    width: 100%;
    text-align: center;
  }
  .lr-subject-show-all {
    margin-left: 0;
  }
  /* 快速語句改由 .lr-phrase-row--hscroll 全寬橫向捲動 */
}

/* ── Default time-window banner (FR-002) ──
   Shares the amber visual language with .lr-tab-filter-banner so both banners feel
   like the same family: a benign, dismissible "you are looking at a filtered slice"
   hint. CTA is a text link (underline on hover) rather than a filled button to avoid
   competing with the primary 搜尋 action above. */
.lr-window-banner {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
  padding: 10px 14px;
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-warning);
  border-radius: 8px;
  font-size: 13px;
  color: var(--ds-warning);
  line-height: 1.4;
}
.lr-window-banner__icon {
  flex-shrink: 0;
  color: var(--ds-warning);
}
.lr-window-banner__text {
  flex: 1 1 auto;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.lr-window-banner__text strong {
  color: var(--ds-warning);
  font-variant-numeric: tabular-nums;
}
.lr-window-banner__sep {
  color: var(--ds-warning);
  opacity: 0.6;
}
.lr-window-banner__hint {
  color: var(--ds-warning);
  opacity: 0.85;
}
.lr-window-banner__cta {
  flex-shrink: 0;
  padding: 6px 10px;
  background: transparent;
  border: none;
  color: var(--ds-warning);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  text-decoration: underline;
  text-underline-offset: 2px;
  transition: color 0.15s;
  min-height: 44px;
}
.lr-window-banner__cta:hover:not(:disabled) {
  color: var(--ds-warning);
}
.lr-window-banner__cta:disabled {
  color: var(--ds-warning);
  opacity: 0.5;
  cursor: not-allowed;
  text-decoration: none;
}

@media (max-width: 640px) {
  .lr-window-banner {
    flex-direction: column;
    align-items: flex-start;
  }
  .lr-window-banner__cta {
    width: 100%;
    text-align: center;
  }
}

/* Load-more slide-up fade — plays when records.length === total (everything loaded).
   Keeps record list layout stable (no jump) and signals "you are done" in a subtle
   way rather than an abrupt disappearance. Reduced-motion users skip the motion. */
.lr-loadmore-slide-enter-active,
.lr-loadmore-slide-leave-active {
  transition: opacity 0.28s ease, transform 0.28s ease, max-height 0.32s ease;
  overflow: hidden;
}
.lr-loadmore-slide-enter-from,
.lr-loadmore-slide-leave-to {
  opacity: 0;
  transform: translateY(-4px);
  max-height: 0;
}
.lr-loadmore-slide-enter-to,
.lr-loadmore-slide-leave-from {
  opacity: 1;
  transform: translateY(0);
  max-height: 320px;
}
@media (prefers-reduced-motion: reduce) {
  .lr-loadmore-slide-enter-active,
  .lr-loadmore-slide-leave-active {
    transition: opacity 0.15s ease;
  }
  .lr-loadmore-slide-enter-from,
  .lr-loadmore-slide-leave-to {
    transform: none;
    max-height: none;
  }
}

/* ── Empty State (FR-007) ── */
.lr-empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 48px 24px;
  gap: 12px;
  text-align: center;
}
.lr-empty-icon {
  color: var(--ds-ink-mute);
}
.lr-empty-title {
  font-size: 16px;
  font-weight: 600;
  color: var(--ds-ink);
}
.lr-empty-desc {
  font-size: 13px;
  color: var(--text-light);
  max-width: 360px;
  line-height: 1.5;
}
.lr-empty-cta {
  margin-top: 4px;
  min-width: 160px;
}

/* ── Load More Hint & Skeleton (FR-002) ── */
.lr-load-more {
  flex-direction: column;
  gap: 10px;
}
.lr-load-more-actions {
  display: flex;
  align-items: stretch;
  gap: 10px;
  flex-wrap: wrap;
  justify-content: center;
}
.lr-load-more-btn,
.lr-load-all-btn {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  min-width: 220px;
  padding: 12px 20px;
  border-radius: 10px;
  cursor: pointer;
  transition: background 0.15s, border-color 0.15s, transform 0.08s;
  font: inherit;
}
.lr-load-more-btn {
  background: var(--card-bg);
  color: var(--ds-ink-mute);
  border: 1px solid var(--ds-canvas-soft);
}
.lr-load-more-btn:hover:not(:disabled) {
  background: var(--ds-canvas-soft);
  border-color: var(--ds-ink-mute);
}
.lr-load-all-btn {
  background: var(--ds-ink-mute);
  color: var(--ds-canvas);
  border: 1px solid var(--ds-ink-mute);
}
.lr-load-all-btn:hover:not(:disabled) {
  background: var(--ds-ink-mute);
  border-color: var(--ds-ink-mute);
}
.lr-load-all-btn .lr-load-more-sub {
  color: rgba(255, 255, 255, 0.85);
}
.lr-load-more-btn:active:not(:disabled),
.lr-load-all-btn:active:not(:disabled) {
  transform: translateY(1px);
}
.lr-load-more-btn:disabled,
.lr-load-all-btn:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
.lr-load-more-title,
.lr-load-all-title {
  font-size: 14px;
  font-weight: 600;
}
.lr-load-more-hint {
  text-align: center;
  font-size: 12px;
  color: var(--text-light);
  line-height: 1.5;
}
.lr-load-more-hint strong {
  color: var(--ds-ink);
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}
.lr-load-more-sub {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: var(--text-light);
  font-weight: 400;
  line-height: 1.5;
  flex-wrap: wrap;
  justify-content: center;
}
.lr-load-more-sub strong {
  color: var(--ds-ink);
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}
.lr-load-more-dot {
  color: var(--ds-canvas-soft);
}
.lr-skeleton-rows {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
  max-width: 640px;
  padding: 8px 0;
}
.lr-skeleton-row {
  height: 44px;
  border-radius: 8px;
  background: linear-gradient(90deg, var(--ds-canvas-soft) 0%, var(--ds-canvas-soft) 50%, var(--ds-canvas-soft) 100%);
  background-size: 200% 100%;
  animation: lrSkeletonShimmer 1.2s ease-in-out infinite;
}
@keyframes lrSkeletonShimmer {
  0% { background-position: 200% 0; }
  100% { background-position: -200% 0; }
}

.lr-table-scroll {
  overflow-x: auto;
}

.lr-preview-row td {
  padding: 0 12px 12px;
  border-top: 0;
}

.lr-preview-row .learning-record-preview {
  margin-top: 0;
}

.lr-table-row {
  cursor: pointer;
  transition: background 0.15s;
}
.lr-table-row.is-selected {
  background: var(--ds-primary-wash);
}
.lr-table-row.lr-row-unfilled {
  background: var(--ds-warning-wash);
}
.lr-table-row.lr-row-urgent {
  background: rgba(251, 146, 60, 0.08);
}
.lr-table-row:hover {
  background: var(--ds-canvas-soft);
}

.fill-badge {
  display: inline-block;
  font-size: 12px;
  font-weight: 600;
  padding: 2px 8px;
  border-radius: 10px;
  line-height: 1.4;
}
.fill-badge.fill-missing {
  background: var(--ds-warning-wash);
  color: var(--ds-primary-text);
}
.fill-badge.fill-done {
  background: var(--ds-success-wash);
  color: var(--ds-success);
}
.fill-badge-na {
  color: var(--text-light);
  font-size: 12px;
}
.lr-parent-feedback-chip { display:inline-flex; align-items:center; gap:3px; margin-top:4px; padding:3px 10px; border-radius:10px; font:inherit; font-size:12px; cursor:pointer; user-select:none; text-align:left; appearance:none; transition: opacity .15s; }
.lr-parent-feedback-chip:hover { opacity:.8; }
.lr-parent-feedback-chip.unread { background:var(--ds-warning-wash); color:var(--ds-danger); font-weight:600; border:1px solid var(--ds-warning-wash); }
.lr-parent-feedback-chip.read { background:var(--ds-canvas-soft); color:var(--ds-ink-mute); border:1px solid var(--ds-canvas-soft); }
.lr-teacher-comment-chip { display:inline-flex; align-items:center; gap:3px; margin-top:4px; padding:3px 10px; border-radius:10px; font-size:12px; user-select:none; }
.lr-teacher-comment-chip.unread { background:var(--ds-canvas-soft); color:var(--ds-ink-mute); font-weight:700; border:1px solid var(--ds-canvas-soft); }
.lr-teacher-comment-chip.read { background:var(--ds-canvas-soft); color:var(--ds-ink-mute); border:1px solid var(--ds-canvas-soft); }

/* 列表視圖 row 高亮 */
tr.lr-row-unread { background: var(--ds-warning-wash); }
.lr-parent-feedback-box { margin-top:12px; padding:12px; border:1px solid var(--ds-canvas-soft); border-radius:12px; background:rgba(92,107,192,.06); }
.lr-parent-feedback-title { font-weight:700; color:var(--ds-ink-mute); margin-bottom:6px; }
.lr-parent-feedback-content { white-space:pre-wrap; line-height:1.6; }
.lr-parent-feedback-time { margin-top:6px; font-size:12px; color:var(--ds-ink-mute); }
.lr-feedback-replies { margin-top:10px; padding-top:10px; border-top:1px dashed var(--ds-canvas-soft); display:flex; flex-direction:column; gap:8px; }
.lr-feedback-reply { padding:8px 10px; border-radius:10px; font-size:13px; max-width:92%; }
.lr-feedback-reply.is-staff { background:var(--ds-canvas); border:1px solid var(--ds-canvas-soft); align-self:flex-start; }
.lr-feedback-reply.is-parent { background:var(--ds-canvas-soft); align-self:flex-end; }
.lr-feedback-reply-who { font-size:12px; font-weight:700; color:var(--ds-ink-mute); display:flex; gap:8px; align-items:baseline; }
.lr-feedback-reply-time { font-weight:400; color:var(--ds-ink-mute); }
.lr-feedback-reply-body { margin-top:3px; color:var(--ds-ink); white-space:pre-wrap; word-break:break-word; }
.lr-feedback-reply-form { margin-top:10px; }
.lr-feedback-reply-label { display:block; font-size:12px; font-weight:600; color:var(--ds-ink-mute); margin-bottom:4px; }
.lr-feedback-reply-form textarea { width:100%; resize:vertical; border:1px solid var(--ds-canvas-soft); border-radius:10px; padding:8px; font:inherit; box-sizing:border-box; }
.lr-teacher-comment-box { margin-top:12px; padding:12px; border:1px solid var(--ds-canvas-soft); border-radius:12px; background:var(--ds-canvas-soft); }
.lr-teacher-comment-title { display:flex; align-items:center; gap:8px; font-weight:700; color:var(--ds-ink-mute); margin-bottom:8px; }
.lr-teacher-comment-author { font-size:12px; font-weight:500; color:var(--ds-ink-mute); }
.lr-teacher-comment-box textarea { width:100%; resize:vertical; }
.lr-teacher-comment-actions { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-top:8px; flex-wrap:wrap; }
.lr-teacher-comment-error { color:var(--ds-danger); font-size:12px; }
.lr-teacher-comment-time { color:var(--ds-ink-mute); font-size:12px; }
.lr-teacher-comment-content { white-space:pre-wrap; line-height:1.6; color:var(--ds-ink); }

.lr-date {
  font-weight: 600;
  display: block;
}

.lr-time {
  font-size: 12px;
  color: var(--text-light);
}

.lr-session-num {
  display: inline-block;
  font-size: 11px;
  font-weight: 600;
  color: var(--ds-ink-mute);
  background: var(--ds-canvas-soft);
  padding: 1px 6px;
  border-radius: 8px;
  margin-left: 4px;
  vertical-align: middle;
  white-space: nowrap;
}

.lr-modal-session-num {
  font-size: 14px;
  font-weight: 600;
  color: var(--ds-ink-mute);
  background: var(--ds-canvas-soft);
  padding: 2px 8px;
  border-radius: 10px;
  margin-left: 8px;
  vertical-align: middle;
  white-space: nowrap;
}

.lr-student-name {
  font-weight: 600;
  font-size: 13.5px;
}

.lr-class-label {
  font-size: 12px;
  color: var(--text-light);
  margin-top: 1px;
}

.lr-actions {
  text-align: right;
}

.lr-actions-inner {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 4px;
}

/* Unified xs button sizing inside action cell */
.lr-actions-inner button {
  margin: 0;
  padding: 4px 10px;
  font-size: 12px;
  border-radius: 6px;
  line-height: 1.5;
  white-space: nowrap;
}

/* Muted danger variant for destructive actions (退回, 刪除) */
.lr-actions-inner button.danger {
  background: var(--ds-danger-wash);
  color: var(--ds-danger);
  border: 1px solid var(--ds-danger-wash);
  font-weight: 500;
  box-shadow: none;
}
.lr-actions-inner button.danger:hover {
  background: var(--ds-danger-wash);
  color: var(--ds-danger);
  border-color: var(--ds-danger);
}

.lr-lock-hint {
  display: inline-block;
  margin-left: 6px;
  font-size: 11px;
  color: var(--ds-warning);
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-warning-wash);
  border-radius: 999px;
  padding: 2px 8px;
  vertical-align: middle;
}

.lr-time-lock-note {
  margin-top: 10px;
  font-size: 12px;
  color: var(--ds-warning);
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-warning-wash);
  border-radius: 8px;
  padding: 8px 10px;
}

.lr-readonly-time {
  min-height: 38px;
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 12px;
  border: 1px solid var(--ds-warning-wash);
  border-radius: 8px;
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
  font-size: 14px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

.lr-lock-badge {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  font-size: 11px;
  font-weight: 600;
  color: var(--ds-warning);
  background: var(--ds-warning-wash);
  border: 1px solid var(--ds-warning-wash);
  border-radius: 4px;
  padding: 1px 5px;
  margin-left: 6px;
  vertical-align: middle;
}

.lr-time-lock-note--inline {
  grid-column: 1 / -1;
  margin-top: -2px;
}

/* 選項圖示預設隱藏，手機版才顯示 */
.lr-radio-icon {
  display: none;
}

/* Status tag variants */
.status-tag.rejected {
  background: var(--danger-bg);
  color: var(--danger);
}
.status-tag.changes-requested {
  background: var(--ds-warning-wash);
  color: var(--ds-warning);
}

/* ── Mobile Card List ── */
.lr-card-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.lr-empty-card {
  text-align: center;
  color: var(--text-light);
  padding: 40px 16px;
  font-size: 14px;
  background: var(--card-bg);
  border-radius: var(--radius);
}

.lr-record-card {
  background: var(--card-bg);
  border-radius: 10px;
  padding: 14px 16px;
  box-shadow: var(--shadow);
  cursor: pointer;
  transition: var(--transition);
}

.lr-record-card:active {
  transform: scale(0.98);
}

.lrc-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 6px;
}

.lrc-date {
  font-weight: 700;
  font-size: 13px;
  color: var(--text-light);
}

.lrc-status {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 10px;
}

.lrc-status.active {
  background: var(--ds-success-wash);
  color: var(--ds-success);
}

.lrc-status.pending {
  background: var(--ds-warning-wash);
  color: var(--ds-primary-text);
}

.lrc-status.rejected {
  background: var(--ds-danger-wash);
  color: var(--ds-danger);
}

.lrc-student {
  font-weight: 700;
  font-size: 16px;
  margin-bottom: 6px;
}

.lrc-meta {
  display: flex;
  align-items: center;
  gap: 8px;
}

.lrc-teacher {
  font-size: 12px;
  color: var(--text-light);
}

.lrc-actions {
  margin-top: 10px;
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}

/* ── Modal ── */
:deep(.lr-modal-overlay) {
  z-index: 13000;
}

:deep(.lr-modal) {
  width: 720px;
  max-width: 95vw;
  max-height: 90vh;
  max-height: 90dvh;
  overflow-y: auto;
  padding: 0;
}

.lr-editor-entry,
.lr-readonly-time {
  min-height: 44px;
}

.lr-readonly-time {
  font-size: var(--tpl-text-body);
}

textarea.lr-editor-entry {
  min-height: 90px;
}

.lr-form--stacked .form-group > label,
.lr-editor-label {
  color: var(--ds-ink);
  font-size: var(--tpl-text-caption);
  font-weight: 600;
}

.lr-form--stacked {
  display: flex;
  flex-direction: column;
  flex: 1 1 auto;
  min-height: 0;
  padding: 0;
}

.lr-editor-hint {
  margin: 4px 0 0;
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-caption);
}

.lr-form-scroll {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  -webkit-overflow-scrolling: touch;
  padding: 24px 28px;
}

.lr-form-actions--modal-footer {
  flex-shrink: 0;
  margin-top: 0;
  padding: 14px 28px calc(14px + env(safe-area-inset-bottom, 0px));
  background: var(--card-bg);
  border-top: 1px solid var(--border);
  box-shadow: 0 -4px 12px rgba(15, 23, 42, 0.06);
}

.lr-form-actions--modal-footer button {
  min-height: 44px;
  font-size: var(--tpl-text-body);
}

/* 橫向快速語句：避免窄螢幕被裁切；全寬可滑 */
.lr-phrase-row--hscroll {
  flex-wrap: nowrap;
  overflow-x: auto;
  overflow-y: visible;
  -webkit-overflow-scrolling: touch;
  padding: 4px 2px 10px;
  margin: 2px -4px 0;
  gap: 8px;
  min-height: 40px;
  overscroll-behavior-x: contain;
}

.lr-phrase-row--hscroll .lr-phrase-btn {
  flex-shrink: 0;
  max-width: min(280px, 85vw);
  white-space: normal;
  text-align: left;
  line-height: 1.25;
  padding: 8px 12px;
  min-height: 44px;
  overflow-wrap: anywhere;
}

:global(.lr-author-snapshots) {
  max-height: calc(100dvh - env(safe-area-inset-top, 0px) - env(safe-area-inset-bottom, 0px) - 2rem);
  grid-template-rows: auto minmax(0, 1fr);
}
.lr-author-snapshots-body {
  min-width: 0;
  overflow: auto;
  overscroll-behavior-y: contain;
  padding: 4px;
}
.lr-author-snapshot {
  display: grid;
  gap: 8px;
  padding-block: 12px;
  border-top: 1px solid var(--ds-hairline);
  font-size: var(--tpl-text-body);
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}
.lr-author-snapshot > :is(p, h4) {
  margin: 0;
}
.lr-author-snapshot > a {
  justify-self: start;
}
.lr-director-note-context {
  display: flex;
  flex-wrap: wrap;
  gap: 0 8px;
  margin: 0;
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-caption);
  overflow-wrap: anywhere;
}
.lr-director-note-context > span {
  min-width: 0;
}

.lr-teacher-change-details {
  display: grid;
  gap: 4px 12px;
  margin: 0;
  font-size: var(--tpl-text-caption);
}
.lr-teacher-change-details > div {
  display: grid;
  grid-template-columns: minmax(5em, max-content) minmax(0, 1fr);
  gap: 8px;
}
.lr-teacher-change-details dt {
  color: var(--ds-ink-secondary);
}
.lr-teacher-change-details dd {
  margin: 0;
  overflow-wrap: anywhere;
}
.lr-teacher-change-picker :deep(.ss-input) {
  min-height: 44px;
  font-size: var(--tpl-text-body);
}
.lr-teacher-change-picker :deep(.ss-dropdown) {
  position: static;
  margin-top: 4px;
}
.lr-teacher-change-picker :deep(.ss-option) {
  min-height: 44px;
  font-size: var(--tpl-text-body);
  overflow-wrap: anywhere;
}
.lr-teacher-change-scope {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 44px;
  padding-block: 4px;
  font-size: var(--tpl-text-body);
  cursor: pointer;
}
.lr-teacher-change-scope > input {
  width: 1.25rem;
  height: 1.25rem;
  flex: none;
}

:deep(.lr-modal-header) {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 20px 28px;
  border-bottom: 1px solid var(--border);
  position: sticky;
  top: 0;
  background: var(--card-bg);
  z-index: 1;
  flex-wrap: wrap;
}

:deep(.lr-modal-header h3) {
  margin: 0;
  font-size: 18px;
}

.lr-modal-header-actions {
  display: flex;
  align-items: center;
  gap: 4px;
}

.lr-download-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 44px;
  min-height: 44px;
  gap: 4px;
  padding: 6px 14px;
  border: 1px solid var(--border);
  border-radius: 8px;
  background: var(--card-bg);
  color: var(--text);
  font-size: 13px;
  cursor: pointer;
  transition: background 0.15s, border-color 0.15s;
  white-space: nowrap;
}
.lr-download-btn:hover:not(:disabled) {
  background: var(--bg);
  border-color: var(--primary);
  color: var(--ds-primary-text);
}
.lr-download-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.lr-download-btn .material-symbols-outlined {
  font-size: 18px;
}

.lr-download-toast {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 6px 14px;
  border-radius: 8px;
  background: var(--success);
  color: var(--ds-canvas);
  font-size: 13px;
  font-weight: 600;
  box-shadow: 0 2px 8px rgba(0,0,0,0.15);
  z-index: 2;
}
.lr-download-toast--page {
  position: fixed;
  top: 16px;
  right: 16px;
  z-index: 14000;
}
.lr-download-toast .material-symbols-outlined { font-size: 16px; }
.lr-download-toast.lr-toast-error { background: var(--danger); }

.lr-toast-enter-active, .lr-toast-leave-active {
  transition: opacity 0.25s, transform 0.25s;
}
.lr-toast-enter-from, .lr-toast-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}

/* ── Form ── */
:deep(.lr-form) {
  padding: 24px 28px;
}

.lr-form-section {
  margin-bottom: 24px;
}

.lr-form-section-title {
  font-size: var(--tpl-text-list);
  font-weight: 700;
  color: var(--ds-ink);
  margin: 0 0 12px;
  padding-bottom: 8px;
  border-bottom: 1px solid var(--ds-hairline);
}

.lr-prev-summary {
  margin-bottom: 12px;
  padding: 10px 12px;
  border: 1px solid var(--border);
  border-radius: 10px;
  background: var(--ds-canvas-soft);
}

.lr-prev-check {
  border-color: var(--primary);
}

.lr-prev-check .lr-prev-summary-head {
  font-size: var(--ds-font-size-sm);
}

.lr-prev-summary-head {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 700;
  color: var(--ds-ink);
  margin-bottom: 8px;
}

.lr-prev-summary-state {
  font-size: 12px;
  color: var(--ds-ink-mute);
}

.lr-prev-summary-state--error {
  color: var(--ds-danger);
}

.lr-prev-summary-body {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.lr-prev-summary-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 12px;
  color: var(--ds-ink);
}

.lr-prev-summary-chip {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  color: var(--ds-danger);
  background: var(--ds-warning-wash);
}

.lr-prev-summary-row {
  display: grid;
  grid-template-columns: 88px 1fr;
  gap: 8px;
  align-items: start;
  font-size: 12px;
  color: var(--ds-ink);
}

.lr-prev-summary-row strong {
  color: var(--ds-ink);
}

:deep(.lr-form-grid) {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px 16px;
}

.lr-required {
  color: var(--danger);
}

.lr-radio-group {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
}

.lr-radio {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-weight: 400;
  cursor: pointer;
  padding: 8px 12px;
  border: 1px solid var(--border);
  border-radius: 6px;
  font-size: var(--tpl-text-caption);
  min-height: 44px;
  transition: var(--transition);
  user-select: none;
}

.lr-radio:has(input:checked) {
  border-color: var(--primary);
  background: var(--primary-bg);
  color: var(--ds-primary-text);
  font-weight: 600;
}

.lr-radio-group .lr-radio input[type="radio"] {
  width: 16px;
  height: 16px;
  min-height: 0;
  padding: 0;
  accent-color: var(--primary);
  cursor: pointer;
  flex-shrink: 0;
}

/* ── Reject Note ── */
.lr-reject-note {
  background: var(--danger-bg);
  border: 1px solid color-mix(in srgb, var(--ds-danger) 40%, var(--ds-hairline));
  border-radius: 8px;
  padding: 14px 18px;
  margin-bottom: 20px;
}

.lr-reject-note-title {
  font-weight: 700;
  font-size: 13px;
  color: var(--danger);
  margin-bottom: 6px;
}

.lr-reject-note p {
  font-size: 13.5px;
  color: var(--ds-danger);
  margin: 0;
  line-height: 1.6;
}

/* ── Form Actions ── */
:deep(.lr-form-actions) {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding-top: 16px;
  border-top: 1px solid var(--border);
}

/* ── Bulk backfill ── */
.bulk-date-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  max-height: 280px;
  overflow-y: auto;
  padding: 4px 0;
}

.bulk-date-item {
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
  padding: 6px 12px;
  border: 2px solid var(--border);
  border-radius: 8px;
  cursor: pointer;
  font-size: 13px;
  transition: var(--transition);
  user-select: none;
}

.bulk-date-item.selected {
  border-color: var(--primary);
  background: var(--primary-bg);
  color: var(--ds-primary-text);
  font-weight: 600;
}

.bulk-date-item.existing {
  opacity: 0.5;
  border-color: var(--ds-success);
  background: var(--ds-success-wash);
}

@media (max-width: 768px) {
  .lr-empty-state {
    padding: 32px 16px;
  }
  .lr-subject-subgroups {
    padding: 8px 8px 12px;
    gap: 10px;
  }
  :deep(.lr-form-grid) {
    grid-template-columns: 1fr;
  }
  :deep(.lr-modal) {
    width: 100%;
    max-width: 100vw;
    max-height: 100vh;
    max-height: 100dvh;
    border-radius: 0;
  }
  :deep(.form-group input),
  :deep(.form-group select),
  :deep(.form-group textarea) {
    font-size: 16px;
  }
}

/* ── Responsive: Phone ── */
@media (max-width: 640px) {
  /* Show cards, hide table */
  .lr-desktop-only {
    display: none !important;
  }
  .lr-mobile-only {
    display: flex !important;
  }

  .lr-page {
    padding: 0;
  }







  /* Modal: full screen bottom sheet on mobile */
  .modal-overlay {
    align-items: flex-end !important;
    padding-bottom: env(safe-area-inset-bottom, 0px);
    box-sizing: border-box;
  }

  :deep(.lr-modal) {
    width: 100%;
    max-width: 100vw;
    max-height: 92vh;
    max-height: 92dvh;
    border-radius: 20px 20px 0 0;
    overflow-y: auto;
    -webkit-overflow-scrolling: touch;
  }

  :deep(.lr-modal-header) {
    padding: 16px 20px;
    border-radius: 20px 20px 0 0;
  }

  :deep(.lr-modal-header h3) {
    font-size: 17px;
  }

  .lr-download-btn .lr-download-label {
    display: none;
  }
  .lr-download-btn {
    padding: 6px 8px;
  }

  .lr-form-scroll {
    padding: 16px 20px 28px;
    scroll-padding-bottom: 32px;
  }

  .lr-draft-bar--modal-anchor {
    padding-left: 20px;
    padding-right: 20px;
  }

  .lr-form-actions--modal-footer {
    padding: 12px 20px calc(16px + env(safe-area-inset-bottom, 0px));
    flex-direction: column-reverse;
    gap: 10px;
  }

  .lr-form-actions--modal-footer button {
    width: 100%;
    padding: 14px;
  }

  :deep(.lr-form-grid) {
    grid-template-columns: 1fr;
    gap: 10px;
  }

  :deep(.form-group input),
  :deep(.form-group select),
  :deep(.form-group textarea) {
    font-size: 16px; /* prevents iOS zoom */
    min-height: 46px;
    padding: 10px 12px;
  }

  :deep(.form-group textarea) {
    min-height: 90px;
    resize: vertical;
    field-sizing: content; /* Chrome 123+ / iOS 17.4+ auto-height */
  }

  .lr-radio-group {
    gap: 6px;
  }

  .lr-radio {
    flex: 1 1 calc(50% - 6px);
    justify-content: center;
    padding: 10px 8px;
    min-height: 44px;
    text-align: center;
  }

  /* HomeworkStatus：2x2 大卡片 */
  .lr-radio-group[data-group="homework"] {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
  }

  .lr-radio-group[data-group="homework"] .lr-radio {
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 12px 8px;
    min-height: 64px;
    border-radius: 10px;
  }

  /* Performance：3 欄橫排 */
  .lr-radio-group[data-group="performance"] {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 8px;
  }

  .lr-radio-group[data-group="performance"] .lr-radio {
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 12px 6px;
    min-height: 64px;
    border-radius: 10px;
  }

  /* 選項圖示手機版顯示 */
  .lr-radio-icon {
    display: block;
    font-size: 20px;
    line-height: 1;
    font-variation-settings: 'FILL' 1, 'wght' 500, 'GRAD' 0, 'opsz' 20;
  }

  /* 選中語意顏色 */
  .lr-radio-group[data-group="homework"] .lr-radio[data-value="completed"]:has(input:checked),
  .lr-radio-group[data-group="performance"] .lr-radio[data-value="good"]:has(input:checked) {
    border-color: var(--success);
    background: var(--ds-success-wash);
    color: var(--success);
  }

  .lr-radio-group[data-group="homework"] .lr-radio[data-value="partial"]:has(input:checked),
  .lr-radio-group[data-group="performance"] .lr-radio[data-value="average"]:has(input:checked) {
    border-color: var(--ds-warning);
    background: var(--ds-warning-wash);
    color: var(--ds-warning);
  }

  .lr-radio-group[data-group="homework"] .lr-radio[data-value="incomplete"]:has(input:checked),
  .lr-radio-group[data-group="homework"] .lr-radio[data-value="missing"]:has(input:checked),
  .lr-radio-group[data-group="performance"] .lr-radio[data-value="bad"]:has(input:checked) {
    border-color: var(--danger);
    background: var(--ds-danger-wash);
    color: var(--danger);
  }

  /* 評量 modal 改為內建底部欄，不再用 sticky（避免與主內容重疊） */

  /* 快捷語句 chip：手機改為 wrap 換行，不再橫向 scroll
     業界做法：Material 3 Suggestion Chip / Apple HIG / WhatsApp 快捷回覆
     皆為 flex-wrap，避免使用者看不到「還有幾顆 chip」與被迫橫滑。
     桌面（min-width:641px）維持原本的 hscroll，避免長條 chip 擠壓表單。 */
  .lr-phrase-row--hscroll {
    flex-wrap: wrap;
    overflow-x: visible;
    overflow-y: visible;
    -webkit-overflow-scrolling: auto;
    margin: 6px 0 0;
    padding: 0;
    gap: 6px;
  }

  .lr-phrase-row--hscroll .lr-phrase-btn {
    flex: 0 0 auto;
    max-width: 100%;
    padding: 8px 12px;
  }

  .bulk-date-grid {
    max-height: 200px;
  }

  .bulk-date-item {
    padding: 6px 10px;
    font-size: 12px;
  }
}

@media (max-width: 480px) {


}

/* ── Draft Status Bar (inside modal) ── */
.lr-draft-bar {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  margin: 0 0 8px;
  border-radius: 6px;
  background: var(--ds-canvas-soft);
  border: 1px solid var(--ds-canvas-soft);
  font-size: 12px;
  color: var(--ds-ink-mute);
}
.lr-draft-bar--error {
  background: var(--ds-warning-wash);
  border-color: var(--ds-warning);
  color: var(--ds-warning);
}
.lr-draft-bar-icon {
  font-size: 16px;
  flex-shrink: 0;
}
.lr-draft-bar-text {
  flex: 1;
  min-width: 0;
}
.lr-draft-bar-clear {
  all: unset;
  cursor: pointer;
  font-size: 11px;
  color: var(--ds-danger);
  padding: 2px 8px;
  border-radius: 4px;
  white-space: nowrap;
}
.lr-draft-bar-clear:hover {
  background: rgba(192, 57, 43, 0.08);
}

/* 評量 Modal：緊貼標題列下方，不參與表單捲動 */
.lr-draft-bar--modal-anchor {
  flex-shrink: 0;
  margin: 0;
  border-radius: 0;
  border-left: none;
  border-right: none;
  border-top: none;
  padding: 8px 28px;
}

/* ── Draft Panel Modal ── */
:global(.lr-draft-panel) {
  max-height: calc(100dvh - env(safe-area-inset-top, 0px) - env(safe-area-inset-bottom, 0px) - 2rem);
  grid-template-rows: auto minmax(0, 1fr);
}
.lr-draft-panel-body {
  min-width: 0;
  overflow: auto;
  overscroll-behavior-y: contain;
  padding: 4px;
}

.lr-draft-empty {
  margin: 0;
  padding-block: 16px;
  font-size: var(--tpl-text-body);
  color: var(--ds-ink-mute);
  text-align: center;
}

.lr-draft-items {
  display: grid;
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
}
.lr-draft-item {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: 8px;
  padding: 12px;
  border-radius: 8px;
  background: var(--ds-canvas);
  border: 1px solid var(--ds-hairline);
}
.lr-draft-item-info {
  overflow-wrap: anywhere;
}
.lr-draft-item-student {
  font-size: var(--tpl-text-body);
  font-weight: 600;
  color: var(--ds-ink);
}
.lr-draft-item-meta,
.lr-draft-item-time {
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-secondary);
  margin-top: 2px;
}
.lr-draft-item-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 0 8px;
}
.lr-draft-item-meta > span {
  white-space: nowrap;
}
.lr-draft-item-meta > .lr-draft-item-subject {
  min-width: 0;
  white-space: normal;
}
.lr-draft-item-delete {
  color: var(--ds-danger);
}

@media (max-width: 600px) {
  .lr-draft-bar {
    font-size: 11px;
    padding: 5px 10px;
  }
}

/* ─────────────────────────────────────────
   iOS-style Teacher View overrides
   Scoped to .lr-page--teacher to avoid
   touching the director view.
───────────────────────────────────────── */
.lr-page--teacher {
  --ios-radius: 14px;
  --ios-shadow: 0 2px 12px rgba(0, 0, 0, 0.07);
  --ios-accent: var(--primary, var(--ds-ink-mute));
  --ios-surface: var(--ds-canvas);
  --ios-surface-secondary: var(--ds-canvas-soft);
  --ios-separator: rgba(0, 0, 0, 0.08);
  --ios-label: var(--ds-ink);
  --ios-label-secondary: var(--ds-ink-mute);
  --ios-label-tertiary: var(--ds-hairline);
  --ios-font: -apple-system, 'SF Pro Text', 'Helvetica Neue', system-ui, sans-serif;
}

/* Teacher filter tabs → iOS segmented control */
.lr-page--teacher .lr-tab-count {
  font-size: 11px;
  background: none;
  color: inherit;
  padding: 0;
  border-radius: 0;
  font-weight: 600;
}
.lr-page--teacher .lr-tab-hint {
  font-family: var(--ios-font);
  font-size: 12px;
  color: var(--ios-label-tertiary);
  margin-top: 10px;
}
/* Record cards → iOS grouped table rows */
.lr-page--teacher .lr-card-view .lr-groups {
  gap: 20px;
  padding: 0;
}
.lr-page--teacher .lr-group {
  background: var(--ios-surface);
  border-radius: var(--ios-radius);
  box-shadow: var(--ios-shadow);
  border: none;
}
.lr-page--teacher .lr-group.is-open :deep(.at-disclosure__head) {
  border-bottom-color: var(--ios-separator);
}
.lr-page--teacher .lr-group :deep(.at-disclosure__head) {
  padding: 12px 16px;
  background: var(--ios-surface);
  font-family: var(--ios-font);
  font-size: var(--ds-font-size-md);
  font-weight: 600;
  color: var(--ios-label-secondary);
  letter-spacing: 0.3px;
  text-transform: uppercase;
}
.lr-page--teacher .lr-group-detail {
  border-top: none;
  padding: 0;
}
.lr-page--teacher .lr-card-grid {
  display: flex;
  flex-direction: column;
  gap: 0;
  padding: 0;
}
.lr-page--teacher .lr-record-card {
  border-radius: 0;
  border: none;
  border-bottom: 1px solid var(--ios-separator);
  box-shadow: none;
  padding: 14px 16px;
  background: var(--ios-surface);
  transition: background 0.15s;
}
.lr-page--teacher .lr-record-card:last-child {
  border-bottom: none;
}
.lr-page--teacher .lr-record-card:hover {
  transform: none;
  box-shadow: none;
  background: rgba(0, 0, 0, 0.02);
  border-color: var(--ios-separator);
}
.lr-page--teacher .lr-record-card:active {
  background: rgba(0, 0, 0, 0.05);
}
.lr-page--teacher .lr-record-card.is-unread {
  border-color: var(--ios-separator);
  box-shadow: none;
}
.lr-page--teacher .lr-record-card__student {
  font-family: var(--ios-font);
  font-weight: 600;
  color: var(--ios-label);
}
.lr-page--teacher .lr-record-card__meta {
  font-family: var(--ios-font);
  color: var(--ios-label-secondary);
}
.lr-page--teacher .lr-record-card__time {
  font-family: var(--ios-font);
  color: var(--ios-label-secondary);
  margin-top: 6px;
}
.lr-page--teacher .lr-record-card__actions {
  margin-top: 10px;
  gap: 8px;
}
/* Status tags */
.lr-page--teacher .status-tag {
  font-family: var(--ios-font);
  font-size: 12px;
  font-weight: 600;
  padding: 3px 9px;
  border-radius: 10px;
  letter-spacing: 0.2px;
}

/* ── Director review polish ──
 * One control level per job: mode → review queue → filters → records.
 * The existing teacher surface keeps its iOS schedule language; this pass is
 * intentionally scoped to the director review surface.
 */
.lr-page:not(.lr-page--teacher) {
  padding-bottom: 48px;
}
.lr-page:not(.lr-page--teacher) .lr-review-tabs {
  border: 0;
  border-radius: 0;
  box-shadow: none;
  background: transparent;
}
.lr-review-tabs {
  margin: 0;
  padding: 0;
}
.lr-page:not(.lr-page--teacher) .lr-review-tabs .lr-toolbar-row {
  gap: 10px 16px;
  margin-top: 8px;
  color: var(--ds-ink-mute);
}
.lr-page:not(.lr-page--teacher) .lr-view-toolbar {
  margin: 12px 0 8px;
}
.lr-page:not(.lr-page--teacher) .lr-groups {
  gap: 12px;
  padding: 0;
}
.lr-page:not(.lr-page--teacher) .lr-group {
  border-color: var(--ds-hairline);
  border-radius: 12px;
  box-shadow: var(--ds-shadow-1);
}
.lr-page:not(.lr-page--teacher) .lr-group :deep(.at-disclosure__head) {
  padding: 14px 16px;
  background: var(--ds-canvas);
}
.lr-page:not(.lr-page--teacher) .lr-subject-subgroups {
  padding: 10px 12px 14px;
  background: var(--ds-canvas-soft);
}
.lr-page:not(.lr-page--teacher) .lr-subject-subgroup {
  border-color: var(--ds-hairline);
  background: var(--ds-canvas);
}
.lr-page:not(.lr-page--teacher) .lr-subject-header {
  padding: 11px 14px;
}
.lr-page:not(.lr-page--teacher) .lr-table-row:hover {
  background: var(--ds-canvas-soft);
}
@media (prefers-reduced-motion: reduce) {
  .lr-page:not(.lr-page--teacher) * { transition-duration: 0.01ms !important; }
}
@media (max-width: 680px) {
}
</style>
