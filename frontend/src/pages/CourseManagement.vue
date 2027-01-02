<template>
  <div class="course-page course-workbench" :class="pageShell">
    <PageHeader class="course-workbench__header" intro-class="course-workbench__intro tw:flex-[1_1_16rem]" data-guide="course-mgmt-header" title="課程查找">
      <template #context>
        <span class="course-workbench__description tw:max-md:hidden">管理「課」：查找課程、排課、堂次與續課。</span>
        <span class="course-workbench__context tw:tabular-nums"><span class="tw:max-md:hidden"> </span><span>目前列表 {{ coursesLoading && !groupedCourses.length ? '—' : groupedCourses.length }} 位學生</span><span v-if="pagination.lastPage > 1"> · 第 {{ pagination.page }} / {{ pagination.lastPage }} 頁</span></span>
      </template>
      <template #help>
        <details class="course-workbench__help" data-testid="course-help">
          <summary class="tw:rounded-full" aria-label="課程使用說明" title="課程使用說明"><Info :size="22" aria-hidden="true" /><span class="course-help-label">先看懂這一頁</span></summary>
          <p>查找、排課與營運；建立、續報與購買請從學生管理進入。</p>
          <div class="course-lens-guidance" role="note" data-testid="course-lens-guidance">
            <span class="material-symbols-outlined course-lens-guidance__icon" aria-hidden="true">near_me</span>
            <div>
              <strong>這一頁適合查找與分流</strong>
              <span>建立、續報、購買與學生資料由「學生管理」負責；本頁保留查找、排課、課程營運與既有課程編輯。</span>
            </div>
          </div>

          <StatStrip class="course-lens-summary tw:mt-3" aria-label="課程管理摘要" data-testid="course-lens-summary">
            <StatItem
              v-for="metric in courseLensMetrics"
              :key="metric.key"
              :label="metric.label"
              :value="metric.value"
              :sub="metric.hint"
              :tone="metric.tone"
              class="course-lens-metric tw:max-lg:last:odd:col-span-2"
              :class="`course-lens-metric--${metric.tone}`"
            />
          </StatStrip>
        </details>
      </template>
      <template #actions>
        <TextSizeToggle />
        <details class="course-tools-menu">
          <summary class="btn-soft course-tools-menu__summary tw:h-12 tw:text-tpl-body">
            <span class="material-symbols-outlined btn-icon" aria-hidden="true">more_horiz</span>
            課務工具
          </summary>
          <div class="course-tools-menu__panel">
            <button class="btn-soft" type="button" @click="expandAllGroups"><span class="material-symbols-outlined btn-icon" aria-hidden="true">unfold_more</span>全部展開</button>
            <button class="btn-soft" type="button" @click="collapseAllGroups"><span class="material-symbols-outlined btn-icon" aria-hidden="true">unfold_less</span>全部收合</button>
            <button class="btn-soft" type="button" @click="showBulkLeaveModal = true">
              <span class="material-symbols-outlined btn-icon" aria-hidden="true">event_busy</span>連假批次請假
            </button>
            <button class="btn-soft" type="button" @click="emit('navigate', 'subject-settings')">
              <span class="material-symbols-outlined btn-icon" aria-hidden="true">library_books</span>管理科目
            </button>
          </div>
        </details>
        <Button type="button" variant="outline" :class="[control.page, 'course-lens-nav-action', phoneAction]" @click="emit('navigate', 'students')"><UserSearch :size="22" aria-hidden="true" />前往學生管理</Button>
        <Button type="button" :class="[control.page, 'course-lens-add-action', phoneAction]" data-testid="course-header-create" @click="openCreateCourse"><Plus :size="22" aria-hidden="true" />新增課程</Button>
      </template>
    </PageHeader>

    <div class="course-header-card" :class="surface.card" data-guide="course-mgmt-filters">
      <div class="course-filter-primary">
        <div class="filter-field">
          <label class="tw:text-tpl-caption" for="course-filter-student">搜尋學生</label>
          <input class="tw:rounded-2xl tw:text-tpl-body" id="course-filter-student" v-model="filters.name" type="search" autocomplete="off" placeholder="學生姓名或課程編號…" @input="onStudentSearch" />
        </div>
        <div class="filter-field">
          <label class="tw:text-tpl-caption" for="course-filter-status">課程狀態</label>
          <select class="tw:rounded-2xl tw:text-tpl-body" id="course-filter-status" v-model="filters.course_status" @change="loadCourses(1)">
            <option value="">全部</option>
            <option value="active">進行中</option>
            <option value="inactive">已暫停</option>
          </select>
        </div>
      </div>
      <div v-if="hasActiveCourseFilters" class="course-active-filters" data-testid="course-active-filters" aria-label="目前篩選條件">
        <Badge v-for="label in activeCourseFilterLabels" :key="label" class="tw:text-tpl-caption" variant="secondary">{{ label }}</Badge>
        <Button variant="ghost" class="course-filter-clear tw:text-tpl-caption" type="button" data-testid="course-filter-clear" @click="clearCourseFilters">清除篩選</Button>
      </div>
      <details class="course-secondary-filters">
        <summary class="tw:text-tpl-body">更多篩選<span class="material-symbols-outlined" aria-hidden="true">tune</span></summary>
        <div class="course-secondary-filters__fields">
          <div class="filter-field">
            <label class="tw:text-tpl-caption" for="course-filter-type">上課類型</label>
            <select class="tw:rounded-2xl tw:text-tpl-body" id="course-filter-type" v-model="filters.class_type" @change="loadCourses(1)">
              <option value="">全部</option>
              <option value="one_on_one">一對一</option>
              <option value="one_on_two">一對二</option>
              <option value="one_on_three">一對三</option>
              <option value="tutoring">輔導</option>
              <option value="trial">試聽</option>
            </select>
          </div>
          <div class="filter-field">
            <label class="tw:text-tpl-caption" for="course-filter-teacher">搜尋老師</label>
            <input class="tw:rounded-2xl tw:text-tpl-body" id="course-filter-teacher" v-model="filters.teacher_name" type="search" autocomplete="off" placeholder="搜尋老師姓名…" @input="debouncedLoad" />
          </div>
        </div>
      </details>
    </div>

    <details class="course-stats-disclosure">
      <summary class="tw:text-tpl-body">
        <span class="course-stats-disclosure__label tw:font-semibold">課程分布</span>
        <span class="course-stats-disclosure__hint tw:text-tpl-caption">課程總覽 {{ courses.length }} 筆・依類型查看</span>
        <span class="material-symbols-outlined" aria-hidden="true">expand_more</span>
      </summary>
      <StatStrip class="stats-strip tw:mt-2" aria-label="本頁課程類型分布">
        <StatItem label="一對一" :value="coursesByType.one_on_one" unit="筆" />
        <StatItem label="一對二" :value="coursesByType.one_on_two" unit="筆" />
        <StatItem label="一對三" :value="coursesByType.one_on_three" unit="筆" />
        <StatItem label="輔導" :value="coursesByType.tutoring" unit="筆" />
        <StatItem label="試聽" :value="coursesByType.trial" unit="筆" />
      </StatStrip>
      <p v-if="coursesBySubject.length" class="stats-subject-deck tw:m-0 tw:mt-3 tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:text-tpl-caption">
        <span class="stats-subject-title tw:font-semibold tw:text-tpl-secondary">科目</span>
        <span v-for="s in coursesBySubject" :key="s.subject" class="stats-strip-subject tw:rounded-full tw:bg-secondary tw:px-3 tw:py-1 tw:font-semibold tw:tabular-nums">{{ s.label }} {{ s.count }}</span>
      </p>
    </details>

    <!-- Post-creation success banner -->
    <transition name="fade">
      <Alert v-if="creationSuccessBanner" tone="success" class="creation-success-banner">
        <div class="tw:flex tw:items-center tw:gap-3 tw:text-tpl-body">
          <span class="material-symbols-outlined tw:shrink-0" aria-hidden="true">check_circle</span>
          <span class="tw:min-w-0 tw:flex-1 tw:text-pretty">{{ creationSuccessBanner }}</span>
          <Button type="button" variant="ghost" size="icon" class="tw:size-11 tw:shrink-0 tw:shadow-none" aria-label="關閉" @click="creationSuccessBanner = null"><span class="material-symbols-outlined" aria-hidden="true">close</span></Button>
        </div>
      </Alert>
    </transition>

    <Alert v-if="courseNavigationError" tone="warning" data-testid="course-link-unavailable">{{ courseNavigationError }}</Alert>
    <Alert v-if="closedCourseNotice" tone="info" data-testid="closed-course-hidden-notice">
      <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-2 tw:text-tpl-body">
        <span class="material-symbols-outlined tw:shrink-0" aria-hidden="true">info</span>
        <span class="tw:min-w-0 tw:flex-1 tw:basis-52 tw:text-pretty">{{ closedCourseNotice.message }}</span>
        <button v-if="closedCourseNotice.canShowAll" :class="rowAction.secondary" type="button" data-testid="closed-course-show-all" @click="showClosedCourseUnderAllStatuses">切到「全部」</button>
        <Button type="button" variant="ghost" size="icon" class="tw:size-11 tw:shrink-0 tw:shadow-none" aria-label="關閉" @click="closedCourseNotice = null"><span class="material-symbols-outlined" aria-hidden="true">close</span></Button>
      </div>
    </Alert>

    <SectionCard v-if="pendingLeaveLoaded || pendingLeaveLoading || pendingLeaveError" class="pending-leave-summary" aria-live="polite">
      <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-4 tw:gap-y-3 tw:px-5 tw:py-4">
        <div class="tw:grid tw:min-w-0 tw:flex-1 tw:basis-60 tw:gap-0.5">
          <h3 class="tw:m-0 tw:text-tpl-list tw:font-bold tw:text-foreground">家長請假待處理</h3>
          <span v-if="pendingLeaveLoading" class="tw:text-tpl-caption tw:text-tpl-secondary">正在同步待辦案件…</span>
          <span v-else-if="pendingLeaveError" :class="['pending-leave-summary__error tw:text-tpl-caption tw:font-semibold', toneText.danger]" role="alert">{{ pendingLeaveError }}</span>
          <span v-else-if="pendingLeaveWorkflows.length" class="tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">先確認案件摘要，再進入主任收件匣完成決策。</span>
          <span v-else class="tw:text-tpl-caption tw:text-tpl-secondary">目前沒有待處理的家長請假。</span>
        </div>
        <button v-if="pendingLeaveWorkflows.length" :class="[rowAction.secondary, 'pending-leave-summary__cta pending-leave-summary__cta--all tw:gap-1 tw:max-md:w-full']" type="button" @click="emit('navigate', { target: 'director', section: 'exception-workflows' })">查看全部請假<span aria-hidden="true">→</span></button>
      </div>
      <div v-if="pendingLeaveLoading" class="tw:grid tw:gap-3 tw:px-5 tw:pb-4" aria-hidden="true">
        <Skeleton v-for="idx in 2" :key="idx" class="pending-leave-case--skeleton tw:h-18 tw:w-full tw:rounded-xl tw:motion-reduce:animate-none" />
      </div>
      <div v-else-if="pendingLeaveError" class="tw:px-5 tw:pb-4">
        <button :class="[rowAction.secondary, 'pending-leave-summary__cta']" type="button" @click="loadCourses(pagination.page)">再試一次</button>
      </div>
      <details v-else-if="pendingLeaveWorkflows.length" class="pending-leave-disclosure tw:border-t tw:border-border">
        <summary class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:px-5 tw:text-tpl-caption tw:font-semibold">查看案件摘要</summary>
        <div>
          <article v-for="workflow in pendingLeavePreview" :key="workflow.id" class="pending-leave-case tw:flex tw:min-h-18 tw:flex-wrap tw:items-center tw:justify-between tw:gap-x-4 tw:gap-y-3 tw:border-t tw:border-border tw:px-5 tw:py-3" data-testid="pending-leave-case">
            <div class="tw:min-w-0 tw:flex-1 tw:basis-60">
              <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                <strong class="tw:text-tpl-body tw:font-semibold tw:whitespace-nowrap">{{ workflow.student?.name || '未命名學生' }}</strong>
                <StatusBadge v-if="workflow.payload?.is_late" tone="warning">臨時請假</StatusBadge>
                <StatusBadge tone="neutral">{{ pendingLeaveStatusLabel(workflow.status) }}</StatusBadge>
              </div>
              <p class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">{{ pendingLeaveSessionLabel(workflow) }}</p>
              <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">原因：<span v-if="workflow.payload?.is_late" :class="['tw:mr-1 tw:font-bold', toneText.warning]">【臨時請假】</span>{{ workflow.payload?.reason || '家長未提供原因' }}</p>
            </div>
            <button :class="[rowAction.primary, 'pending-leave-case__cta tw:gap-1 tw:max-md:w-full']" type="button" :aria-label="`處理這筆請假：${workflow.student?.name || '未命名學生'}`" @click="openPendingLeaveWorkflow(workflow)">處理這筆請假<span aria-hidden="true">→</span></button>
          </article>
          <div v-if="pendingLeaveWorkflows.length > pendingLeavePreview.length" class="tw:border-t tw:border-border tw:px-5 tw:py-2">
            <button :class="[rowAction.secondary, 'pending-leave-summary__more']" type="button" @click="emit('navigate', { target: 'director', section: 'exception-workflows' })">還有 {{ pendingLeaveWorkflows.length - pendingLeavePreview.length }} 筆，查看全部</button>
          </div>
        </div>
      </details>
    </SectionCard>

    <!-- Course Table -->
    <div ref="courseTableCard" class="table-card course-list-surface" data-guide="course-mgmt-table" tabindex="-1">
      <Alert v-if="listRefreshFailed" tone="danger" title="課程列表載入失敗" data-testid="course-list-refresh-failed" class="tw:mb-4"><p>畫面可能不是最新資料，請稍後重新整理頁面。</p></Alert>
      <div v-if="coursesLoading && !groupedCourses.length" class="course-list-skeleton tw:grid tw:gap-4" role="status" aria-label="課程資料載入中">
        <SectionCard v-for="idx in 3" :key="idx" class="course-skeleton-group">
          <div class="tw:flex tw:items-center tw:gap-3 tw:px-5 tw:py-4">
            <Skeleton class="tw:h-6 tw:w-1/3 tw:rounded-full tw:motion-reduce:animate-none" />
          </div>
          <div class="tw:grid tw:gap-px tw:border-t tw:border-border">
            <Skeleton class="tw:mx-5 tw:my-3 tw:h-18 tw:rounded-xl tw:motion-reduce:animate-none" />
            <Skeleton v-if="idx < 3" class="tw:mx-5 tw:mb-3 tw:h-18 tw:w-3/5 tw:rounded-xl tw:motion-reduce:animate-none" />
          </div>
        </SectionCard>
      </div>
      <div v-else-if="groupedCourses.length" class="grouped-course-list" :class="{ 'focus-fullscreen-mode': focusedStudentKey }">
        <div v-if="focusedStudentKey" class="focus-mode-banner">
          <span>專注模式：只顯示 {{ visibleGroups[0]?.student_name }}</span>
          <button @click="focusedStudentKey = null">✕ 取消專注</button>
          <span v-if="hasActiveCourseFilters" class="focus-mode-filters tw:text-tpl-caption">篩選仍套用：{{ activeCourseFilterLabels.join('、') }}</span>
        </div>
        <SectionCard
          v-for="group in visibleGroups"
          :key="group.key"
          class="student-group-card tw:min-w-0 tw:overflow-visible"
        >
          <CollapsibleGroup
            toggle-class="student-group-toggle"
            :toggle-id="studentGroupToggleId(group.key)"
            :expanded="expandedStudentGroups.has(group.key)"
            :controls="studentGroupPanelId(group.key, studentGroupTab(group.key))"
            @toggle="toggleStudentGroup(group.key)"
          >
            <template #title>
              <span class="cell-student tw:whitespace-nowrap">{{ group.student_name }}</span>
              <span v-if="group.school_grade" class="student-group-school-grade tw:text-tpl-caption tw:font-normal tw:whitespace-nowrap tw:text-tpl-secondary" data-testid="student-school-grade">{{ group.school_grade }}</span>
              <StatusBadge v-if="groupHasPausedCourse(group)" tone="warning" class="student-group-paused-badge">含暫停課程</StatusBadge>
            </template>
            <template #meta>
              <span class="tw:whitespace-nowrap">{{ activeCourses(group).filter(isActiveCourse).length }} 筆進行中</span>
              <span v-if="historyCourses(group).length" class="student-group-history-count tw:whitespace-nowrap"><span aria-hidden="true">・</span>{{ historyCourses(group).length }} 筆歷史</span>
            </template>
            <template #actions>
              <div class="student-group-header-actions">
                <Button
                  type="button"
                  size="icon"
                  :variant="focusedStudentKey === group.key ? 'default' : 'outline'"
                  class="focus-btn tw:size-11 tw:px-0 tw:shadow-none"
                  @click="focusStudent(group, $event)"
                  :aria-label="focusedStudentKey === group.key ? `取消專注 ${group.student_name}` : `專注 ${group.student_name}`"
                  :title="focusedStudentKey === group.key ? '取消專注' : '專注此學生'"
                ><Focus :size="20" aria-hidden="true" /></Button>
              </div>
            </template>
          </CollapsibleGroup>
          <div
            :class="[pageTabs.list, 'student-group-view-tabs tw:px-4']"
            role="tablist"
            aria-label="學生課程與帳務"
            data-testid="student-group-view-tabs"
            @click.stop
            @keydown="handleStudentGroupTabKeydown(group, $event)"
          >
            <button
              type="button"
              :class="[pageTabs.tab(studentGroupTab(group.key) === 'courses'), 'student-group-view-tab', { active: studentGroupTab(group.key) === 'courses' }]"
              role="tab"
              :id="studentGroupTabId(group.key, 'courses')"
              data-testid="student-tab-courses"
              :aria-selected="studentGroupTab(group.key) === 'courses'"
              :aria-controls="studentGroupPanelId(group.key, 'courses')"
              :tabindex="studentGroupTab(group.key) === 'courses' ? 0 : -1"
              @click.stop="selectStudentGroupTab(group, 'courses', $event)"
            >課程資料</button>
            <button
              type="button"
              :class="[pageTabs.tab(studentGroupTab(group.key) === 'billing'), 'student-group-view-tab', { active: studentGroupTab(group.key) === 'billing' }]"
              role="tab"
              :id="studentGroupTabId(group.key, 'billing')"
              data-testid="student-tab-billing"
              :aria-selected="studentGroupTab(group.key) === 'billing'"
              :aria-controls="studentGroupPanelId(group.key, 'billing')"
              :tabindex="studentGroupTab(group.key) === 'billing' ? 0 : -1"
              @click.stop="selectStudentGroupTab(group, 'billing', $event)"
            >帳務資料</button>
          </div>
          <div
            v-if="expandedStudentGroups.has(group.key) && studentGroupTab(group.key) === 'courses'"
            :id="studentGroupPanelId(group.key, 'courses')"
            class="table-wrap group-table-wrap"
            role="tabpanel"
            tabindex="0"
            :aria-labelledby="studentGroupTabId(group.key, 'courses')"
          >
            <template v-for="segment in courseDisplaySections(group)" :key="segment.key">
            <template v-if="segment.kind === 'working'">
            <div class="course-contract-list" role="list" aria-label="課程合約">
              <div :class="['contract-list-head', contractGrid.head]" aria-hidden="true">
                <span>科目・老師</span><span>下一堂</span><span>堂數</span><span>繳費</span><span class="tw:sr-only">操作</span>
              </div>
              <div class="contract-list-items" role="presentation">
                <template v-if="activeCourses(group).length === 0">
                  <div>
                    <div class="empty-active-courses">
                      <div class="empty-active-courses__inner">
                        <span class="material-symbols-outlined empty-active-courses__icon" aria-hidden="true">school</span>
                        <span class="empty-active-courses__text">目前沒有進行中的課程</span>
                        <span v-if="historyCourses(group).length" class="empty-active-courses__hint">下方有 {{ historyCourses(group).length }} 筆歷史課程</span>
                      </div>
                    </div>
                  </div>
                </template>
                <template v-for="c in segment.courses" :key="c.id">
                  <article class="contract-item tw:min-w-0 tw:border-0 tw:border-t tw:border-solid tw:border-border tw:px-4 tw:py-4 tw:md:px-5" role="listitem">
                  <!-- Full-width status strip for paused courses (enterprise-style notice row) -->
                  <div v-if="c.status === 'inactive' && !effectiveClosedReason(c)" class="paused-notice-row tw:mb-3" role="status">
                    <div class="paused-notice-td">
                      <div class="paused-notice tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1 tw:rounded-2xl tw:bg-[var(--ds-warning-wash)] tw:px-4 tw:py-2 tw:text-tpl-caption tw:text-[var(--ds-warning-text)]">
                        <span class="paused-notice__dot tw:size-1.5 tw:shrink-0 tw:rounded-full tw:bg-current" aria-hidden="true"></span>
                        <span class="paused-notice__label tw:font-semibold tw:whitespace-nowrap">課程暫停中</span>
                        <span class="paused-notice__sep" aria-hidden="true">·</span>
                        <span class="paused-notice__desc tw:min-w-[12rem] tw:flex-1 tw:text-pretty">未恢復前不排新課、不計入待辦</span>
                        <button v-if="c.closed_reason !== 'waived'" :class="[rowAction.secondary, 'paused-notice__btn']" type="button" @click.stop="requestCoursePause(c)">▶ 恢復課程</button>
                      </div>
                    </div>
                  </div>
                  <div :class="['course-row', courseRowClass(c), contractGrid.row]" :data-contract-id="c.id">
                    <div :class="['td-subject', contractGrid.subject]" data-col="subject">
                      <span class="contract-field-label tw:sr-only">科目・老師</span>
                      <CoursePaymentReviewNotice v-if="isClosedReason(effectiveClosedReason(c)) && closedPaymentState(c) === 'review'" :course="c" @review="openClosedCoursePaymentReview" />
                      <div v-else-if="isClosedReason(effectiveClosedReason(c))" class="settled-course-callout tw:mb-2 tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-2 tw:gap-y-0.5 tw:rounded-2xl tw:bg-[var(--ds-success-wash)] tw:px-3 tw:py-2 tw:text-tpl-caption tw:text-[var(--ds-success-text)]" role="status">
                        <span class="settled-course-callout__icon" aria-hidden="true">✅</span>
                        <span class="settled-course-callout__main tw:font-semibold">{{ effectiveClosedReason(c) === 'contract_amended' ? '合約已提前結束' : '已結案' }}</span>
                        <span class="settled-course-callout__sub tw:min-w-0 tw:text-pretty">{{ effectiveClosedReason(c) === 'converted_trial' ? '已轉正式，試聽紀錄保留' : (closedPaymentState(c) === 'unknown' ? PAYMENT_STATUS_LOADING_LABEL : closedPaymentState(c) === 'pending' ? '尚未完成繳費' : (effectiveClosedReason(c) === 'waived' ? `欠款：${WAIVED_LABEL}` : effectiveClosedReason(c) === 'settled' ? '手動結案，無需續報' : (effectiveClosedReason(c) === 'contract_amended' ? '堂數已調整結束' : '堂數已用完'))) }}</span>
                        <button v-if="canWaiveClosed(c)" :class="rowAction.secondary" type="button" :data-testid="`course-waive-${c.id}`" @click.stop="openWaive(c, group)">改成「{{ WAIVED_LABEL }}」</button>
                      </div>
                      <div class="subject-line tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1.5">
                        <span :class="['subject-name', factRow.value, 'tw:text-tpl-body', { 'tw:text-tpl-secondary': c.status === 'inactive' }]">{{ getSubjectLabel(c.subject) }}</span><span class="subject-teacher tw:text-tpl-body tw:font-normal tw:whitespace-nowrap tw:text-tpl-secondary">{{ c.teacher_name || '待指派' }}</span>
                        <StatusBadge v-if="classificationUnknown(c)" tone="warning" :title="UNKNOWN_CLASSIFICATION_HINT">分類資料不足</StatusBadge>
                        <StatusBadge v-if="isPackageMember(c)" tone="neutral" :title="c.PackageName || '多科方案'">方案</StatusBadge>
                        <StatusBadge v-else-if="isClosedReason(effectiveClosedReason(c)) && closedPaymentState(c) !== 'review'" tone="success">{{ effectiveClosedReason(c) === 'waived' ? WAIVED_LABEL : closedPaymentState(c) === 'unknown' ? PAYMENT_STATUS_LOADING_LABEL : closedPaymentState(c) === 'pending' ? ENDED_PENDING_LABEL : '已結案' }}</StatusBadge>
                      </div>
                      <CourseUsageReviewNotice v-if="c.usage_balance_status === 'review_required'" :course="c" @sessions="openUsageReviewSessions(c)" @ledger="openLedgerForCourse(c)" />
                      <div class="tw:mt-1 tw:flex tw:flex-wrap tw:gap-x-3 tw:text-tpl-caption tw:text-tpl-secondary">
                        <small class="class-type-line tw:inline-block tw:whitespace-nowrap">{{ classTypeLabel(c.class_type) }}</small>
                        <small class="class-type-line tw:inline-block tw:whitespace-nowrap">開課 {{ contractStartDate(c) || '未填' }}</small>
                      </div>
                      <!-- Warnings stay in the always-visible first cell so the phone layout never hides them. -->
                      <div class="row-warnings tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1.5 tw:empty:hidden" data-testid="row-warnings">
                      <!-- #2007 phase 2: up to 3 warning badges used to stack inline after the
                           time string, competing with it for attention. Collapse to one summary
                           chip on its own line; the full list is still in its tooltip. -->
                      <template v-for="w in rowWarningSummary(group, c)" :key="w.label">
                        <div v-if="!duplicatesUsageReviewButton(c, w)" class="course-row-badges">
                          <StatusBadge :tone="w.tone === 'info' ? 'neutral' : w.tone" :class="['row-badge', 'row-badge--' + w.tone, 'tw:whitespace-normal tw:text-left']" :title="w.title">{{ w.label }}</StatusBadge>
                        </div>
                      </template>
                      <span v-if="isTutoringBillingAnomaly(c)" :class="['payment-anomaly-hint', 'tw:text-tpl-caption tw:font-semibold', toneText.danger]" role="alert">帳務資料需修正，請由主任檢查帳務中心。</span>
                      <div v-if="c.payment_status === 'paid' && c.latest_payment_report_id" class="field-hint tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1 tw:text-tpl-caption tw:text-tpl-secondary">
                        已繳清；另有回報待核對。
                        <button type="button" :class="rowAction.secondary" @click="openLedgerForCourse(c)">查看待核對回報</button>
                      </div>
                      </div>
                    </div>
                    <div :class="['cell-schedule', contractGrid.fact]" data-col="next">
                      <span class="contract-field-label tw:mb-1 tw:block tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary tw:lg:sr-only">下一堂</span>
                      <div class="upcoming-session-preview tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-2 tw:gap-y-1 tw:text-tpl-body tw:tabular-nums" aria-label="下一堂">
                        <span v-if="coursesLoading" class="tw:text-tpl-caption tw:text-tpl-secondary">載入中…</span>
                        <template v-else-if="sessionDataLoadFailed">
                          <span class="session-load-error-hint tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">暫時無法載入。</span>
                          <button type="button" :class="[rowAction.secondary, 'upcoming-session-preview__retry']" :aria-label="`重新載入${getSubjectLabel(c.subject)}上課日期`" @click.stop="retryLoadCourseSessions(c)">重新載入</button>
                        </template>
                        <template v-else>
                          <span v-for="unit in upcomingSessionPreview(c, { todayYmd, limit: 1 }).visible" :key="sessionRowKey(unit)" class="upcoming-session-preview__item tw:font-semibold">
                            {{ formatSessionChipDate(unit) }}<span v-if="unit.isProjected" class="upcoming-session-preview__projected tw:text-tpl-caption tw:font-normal tw:text-tpl-secondary"> 預排</span>
                          </span>
                          <span v-if="upcomingSessionPreview(c, { todayYmd, limit: 1 }).total === 0" class="tw:text-tpl-secondary">{{ formatDayTimeSlotLines(c).length ? '暫無下一堂' : '未排定' }}</span>
                        </template>
                      </div>
                      <button
                        v-if="courseManagerEnabled"
                        type="button"
                        :class="[rowAction.secondaryWrap, 'tw:mt-2']"
                        :aria-label="`查看上課日期：${[c.student_name, getSubjectLabel(c.subject), contractStartDate(c)].filter(Boolean).join('，')}`"
                        aria-haspopup="dialog"
                        @click.stop="openCourseManager(c, 'sessions')"
                      >查看上課日期</button>
                    </div>
                    <div data-col="remaining" :class="['cell-remaining', contractGrid.fact, { 'low': isSessionMode(c) && isLowRemaining(displayRemainingSessions(c)) }]">
                      <span class="contract-field-label tw:mb-1 tw:block tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary tw:lg:sr-only">堂數</span>
                      <span :class="['remaining-value tw:text-tpl-body tw:font-semibold tw:tabular-nums', remainingValueTone(c)]">{{ listLessonLabel(c) }}</span><span v-if="isSessionMode(c) && isPackageMember(c)" class="tag-package-hint tw:ml-1 tw:text-tpl-caption tw:font-normal tw:whitespace-nowrap tw:text-tpl-secondary">（方案共用）</span>
                      <small v-if="isSessionMode(c)" :class="['contract-count-source', factRow.sub, 'tw:tabular-nums']"><template v-if="isPackageMember(c)">方案共用 {{ getPackageTotalSessions(c) }} 堂</template><template v-else>購買 {{ getPurchasedSessions(c) }} 堂</template></small>
                      <Button v-if="isSessionMode(c) && isPackageMember(c) && isDirectorRole(userRole)" type="button" variant="link" class="tw:min-h-11 tw:px-0"
                        aria-haspopup="dialog" :aria-label="(c.student_name || '') + getSubjectLabel(c.subject) + '各期堂數'" @click.stop="historyCourse = c">各期堂數</Button>
                    </div>
                    <div data-col="payment" :class="contractGrid.factWide">
                      <span class="contract-field-label tw:mb-1 tw:block tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary tw:lg:sr-only">繳費</span>
                      <div class="payment-status-and-action" :data-course-id="c.id">
                        <StatusBadge
                          :tone="paymentStatusTone(c)"
                          :class="['payment-status-badge', { 'payment-status-badge--short': paymentStatusChipText(c) !== paymentStatusButtonLabel(c) }, 'tw:max-w-full tw:cursor-default', paymentStatusChipText(c).length <= PAYMENT_CHIP_NOWRAP_MAX ? 'tw:whitespace-nowrap' : 'tw:whitespace-normal tw:text-left']"
                          role="status"
                          :title="paymentStatusHelpTitle(c)"
                          :aria-label="paymentStatusButtonLabel(c)"
                        >{{ paymentStatusChipText(c) }}</StatusBadge>
                      </div>
                    </div>
                    <div :class="contractGrid.actions">
                    <div class="cell-actions">
                      <!-- Same primary + ⋯ with the course manager on (production): the payment entry stays on the row (in-app #396). -->
                      <template v-for="m in [simpleRowModel(c)]" :key="c.id">
                      <div class="action-btns-row action-btns-row--model tw:flex tw:flex-wrap tw:items-center tw:gap-2" data-testid="course-row-actions">
                        <button
                          type="button"
                          :class="[rowAction.primary, 'course-primary-action tw:max-md:flex-1']"
                          data-testid="course-row-primary"
                          :data-action="m.primary.id"
                          @click="runRowAction(c, m.primary.id)"
                        >{{ m.primary.label }}</button>
                        <button
                          v-if="courseManagerEnabled"
                          type="button"
                          :class="[rowAction.secondary, 'course-manager-open']"
                          data-testid="course-manager-open"
                          @click="openCourseManager(c)"
                        >管理課程</button>
                        <ActionMenu
                          :groups="m.groups"
                          :label="`${getSubjectLabel(c.subject)} 的更多課程操作`"
                          :trigger-class="`action-menu-trigger ${rowAction.menu}`"
                          @select="(id) => runRowAction(c, id)"
                        />
                      </div>
                      </template>
                    </div>
                    </div>
                  </div>
                  <div v-if="!courseManagerEnabled && expandedDates.has(c.id)" :class="['dates-row', { 'dates-row-paused': c.status === 'inactive' }]">
                    <div>
                      <div class="detail-panel tw:rounded-2xl">
                        <div class="detail-summary">
                          <div v-if="courseMemo(c)" class="memo-line">備註：{{ courseMemo(c) }}</div>
                          <div v-if="coursePaymentSummary(c)" class="payment-summary-line" role="note">
                            <span class="payment-summary-label">最近繳費：</span>{{ formatPaymentSummary(c.latest_payment_summary) }}
                          </div>
                          <div v-if="c.last_paid_at" class="paid-date-hint">{{ c.last_paid_at }}</div>
                          <div v-if="formatDayTimeSlotLines(c).length > 0" class="schedule-slot-lines">
                            <div
                              v-for="(line, sidx) in formatDayTimeSlotLines(c)"
                              :key="`${c.id}-slot-${sidx}`"
                              class="schedule-slot-line"
                              >
                              {{ line }}
                            </div>
                          </div>
                          <span v-else-if="(c.days_of_week || []).length > 0">
                            {{ (c.days_of_week || []).map(d => dayLabel(d)).join('、') }} {{ c.start_time }}~{{ c.end_time }}
                          </span>
                          <span v-else-if="c.day_of_week">
                            {{ dayLabel(c.day_of_week) }} {{ c.start_time }}~{{ c.end_time }}
                          </span>
                          <span v-else class="hint">未排定</span>
                        </div>
                        <div class="detail-meta">
                          <span class="detail-item"><span class="detail-label">{{ getRateUnitDisplayLabel(c) }}</span> ${{ sessionPrice(c) }}</span>
                          <span class="detail-item">
                            <span class="detail-label">{{ isMonthlyMode(c) ? '已上堂費用' : '總費用' }}</span>
                            <strong>${{ isMonthlyMode(c) ? monthlyAttendedFee(c) : totalPrice(c) }}</strong>
                          </span>
                          <span class="detail-item" v-if="c.branch_name || c.room_name"><span class="detail-label">地點</span> {{ [c.branch_name, c.room_name].filter(Boolean).join(' — ') }}</span>
                          <span class="detail-item"><span class="detail-label">繳費方式</span>
                            <template v-if="c.payment_type === 'session'">堂數制</template>
                            <template v-else>月結<template v-if="c.settlement_day">（每月{{ c.settlement_day }}號）</template></template>
                          </span>
                        </div>
                        <div class="dates-panel">
                          <div class="dates-panel-heading">
                            <strong :id="`course-usage-session-heading-${c.id}`" class="dates-panel-title" tabindex="-1">上課日期（{{ courseSessionSummaryText(c) }}）</strong>
                          <button v-if="monthlySummaryState(c)?.status === 'error'" type="button" class="small primary" @click.stop="refreshMonthlySummary(c)">重新載入出席</button>
                            <span
                              v-if="sessionDataLoadFailed || planningStatusVisible(c)"
                              role="status"
                              :class="[
                                'drift-hint',
                                sessionDataLoadFailed || planningStatusFor(c)?.severity === 'danger' ? 'session-load-error-hint' : null,
                                !sessionDataLoadFailed && planningStatusFor(c)?.severity === 'info' ? 'drift-hint-info' : null,
                              ]"
                            >
                              <strong>{{ sessionDataLoadFailed ? '堂次載入失敗' : planningStatusFor(c).title }}</strong>
                              — {{ sessionDataLoadFailed ? '目前無法確認最新堂次狀態，尚未變更。' : planningStatusFor(c).message }}
                              <button
                                v-if="sessionDataLoadFailed"
                                type="button" class="small primary" style="margin-left:6px"
                                @click.stop="retryLoadCourseSessions(c)"
                              >重新載入</button>
                              <button
                                v-else-if="['quick_add','arrange_makeup'].includes(planningStatusFor(c)?.action) && canQuickAddSession(c)"
                                type="button" class="small primary" style="margin-left:6px"
                                @click.stop="openQuickAddSessionModal(c)"
                              >{{ planningStatusFor(c)?.action === 'arrange_makeup' ? '安排補課' : '補排堂次' }}</button>
                            </span>
                            <SharedPoolRebalanceButton v-if="canRebalance(c)" :branch-id="props.branchId" :package-id="Number(c.PackageID ?? c.package_id)" @done="reloadCoursesQuietly()" />
                            <span v-if="primarySessionUnits(c).length === 0" class="hint">無法計算（請確認排課設定）</span>
                            <button
                              v-if="cancelledSessionCount(c) > 0"
                              type="button"
                              class="notes-toggle-btn"
                              @click.stop="toggleCancelledSessions(c.id)"
                              :title="showCancelledSessions.has(c.id) ? '隱藏已取消／已調走' : '顯示已取消／已調走'"
                            >
                              {{ showCancelledSessions.has(c.id) ? '已調走／取消 ▲' : `含 ${cancelledSessionCount(c)} 堂已調走／取消 ▼` }}
                            </button>
                            <button class="notes-toggle-btn" @click.stop="toggleSessionNotes" :title="showSessionNotes ? '隱藏備註' : '顯示備註'">
                              {{ showSessionNotes ? '備註 ▲' : '備註 ▼' }}
                            </button>
                            <button
                              v-if="courseSessionCalendarEnabled"
                              type="button"
                              class="notes-toggle-btn"
                              data-testid="course-session-calendar-toggle"
                              @click.stop="toggleCourseSessionCalendar(c.id)"
                              :title="courseSessionCalendarOpen.has(c.id) ? '關閉排課行事曆' : '開啟排課行事曆'"
                            >
                              {{ courseSessionCalendarOpen.has(c.id) ? '行事曆 ▲' : '行事曆 ▼' }}
                            </button>
                          </div>
                          <CourseSessionCalendar
                            v-if="courseSessionCalendarEnabled && courseSessionCalendarOpen.has(c.id)"
                            :course="c"
                            :sessions="primarySessionUnits(c)"
                            :create-enabled="resolveCourseSessionCreateWriter(c) !== 'none'"
                            @create-day="(payload) => openCourseSessionCalendarCreate(c, payload)"
                          />
                          <div v-if="primarySessionUnits(c).length > 0" class="session-chip-filter" role="group" aria-label="篩選堂次" data-testid="session-chip-filter">
                            <Button
                              v-for="f in SESSION_CHIP_FILTERS"
                              :key="f.value"
                              type="button"
                              size="xs"
                              :variant="sessionChipFilter === f.value ? 'secondary' : 'ghost'"
                              :aria-pressed="sessionChipFilter === f.value"
                              @click.stop="sessionChipFilter = f.value"
                            >{{ f.label }}</Button>
                          </div>
                          <p v-if="primarySessionUnits(c).length > 0 && filteredSessionUnits(c, sessionChipFilter).length === 0" class="hint" data-testid="session-chip-filter-empty">沒有符合這個篩選的堂次。</p>
                          <div v-if="filteredSessionUnits(c, sessionChipFilter).length > 0" class="dates-chip-grid">
                            <button
                              v-for="u in filteredSessionUnits(c, sessionChipFilter)"
                              :key="sessionRowKey(u)"
                              type="button"
                              :class="[
                                'date-chip',
                                'date-chip-clickable',
                                u.isProjected ? 'date-chip--projected' : 'date-chip--materialized',
                                getSessionStateClass(c, (u.date || '').slice(0,10), u.id)
                              ]"
                              :title="projectedChipTitle(c, u)"
                              @click="openSessionEdit(c, (u.date || '').slice(0,10), u.id, u)"
                            >
                              <template v-if="getSessionNumber(c, (u.date || '').slice(0,10), u.id)"><span class="chip-seq">第{{ getSessionNumber(c, (u.date || '').slice(0,10), u.id) }}堂</span></template><span class="chip-date">{{ formatSessionChipDate(u) }}</span><template v-if="u.isProjected"><span class="chip-state chip-state--projected">{{ projectedSessionLabel(u.date) }}<template v-if="isSessionModeCourse(c) && projectedSessionLabel(u.date) === '預排'">・未建課</template></span></template><template v-else-if="getSessionStateLabel(c, (u.date || '').slice(0,10), u.id)"><span class="chip-state">{{ getSessionStateLabel(c, (u.date || '').slice(0,10), u.id) }}</span></template><template v-if="u.isContractException"><span class="chip-state">例外</span></template><template v-if="u.beforeContractStart"><span class="chip-state chip-state--outside" title="這堂課的日期早於合約開始日，已歸到這份合約">合約期間外</span></template><template v-if="showSessionNotes && isUserNote(u.note)"><span class="chip-note-text">{{ u.note }}</span></template>
                            </button>
                          </div>
                          <div v-if="showCancelledSessions.has(c.id) && movedOrCancelledUnits(c).length > 0" class="dates-chip-grid cancelled-sessions-grid" style="margin-top:8px">
                            <component
                              :is="canRestoreCancelled(u) ? 'button' : 'span'"
                              v-for="u in movedOrCancelledUnits(c)"
                              :key="'cx-' + sessionRowKey(u)"
                              class="date-chip cancelled"
                              :type="canRestoreCancelled(u) ? 'button' : undefined"
                              data-testid="cancelled-chip"
                              :title="canRestoreCancelled(u) ? '復原這堂已取消的課' : getSessionTooltip(c, (u.date || '').slice(0,10), u.id)"
                              @click="canRestoreCancelled(u) && openRestoreCancelled(u)"
                            >
                              <span class="chip-date">{{ formatSessionChipDate(u) }}</span>
                              <span class="chip-state">已取消</span>
                            </component>
                          </div>
                        </div>
                        <!-- Pending makeup schedules (issue #527) -->
                        <div v-if="(pendingMakeupsByCourse[c.id] ?? []).length > 0" class="pending-makeups-panel">
                          <strong class="pending-makeups-title">待補課（{{ (pendingMakeupsByCourse[c.id] ?? []).length }} 堂）</strong>
                          <div class="pending-makeups-list">
                            <div
                              v-for="ms in pendingMakeupsByCourse[c.id]"
                              :key="ms.id"
                              class="pending-makeup-row"
                            >
                              <span class="pending-makeup-date">{{ formatMakeupDate(ms) }}</span>
                              <button class="small pending-makeup-cancel" @click="cancelMakeupSchedule(ms, c)">取消補課</button>
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                  </article>
                </template>
              </div>
            </div>
            </template>
            <!-- History courses collapsible section -->
            <div v-else class="history-section tw:border-0 tw:border-t tw:border-solid tw:border-border">
              <div class="tw:px-4 tw:md:px-5">
                <button
                  type="button"
                  class="history-section__toggle tw:flex tw:min-h-14 tw:w-full tw:cursor-pointer tw:items-center tw:gap-2 tw:rounded-2xl tw:border-0 tw:bg-transparent tw:p-0 tw:text-left tw:text-tpl-body tw:font-semibold tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
                  :aria-expanded="expandedHistoryGroups.has(historySegmentKey(group.key, segment.key))"
                  :aria-controls="historyGroupPanelId(group.key, segment.key)"
                  @click="toggleHistoryGroup(historySegmentKey(group.key, segment.key))"
                >
                  <ChevronRight :size="22" aria-hidden="true" :class="['tw:shrink-0 tw:text-tpl-secondary tw:transition-transform tw:motion-reduce:transition-none', expandedHistoryGroups.has(historySegmentKey(group.key, segment.key)) ? 'tw:rotate-90' : '']" />
                  <span class="history-section__label">歷史課程</span>
                  <span class="history-section__count tw:text-tpl-caption tw:font-semibold tw:tabular-nums tw:text-tpl-secondary">{{ segment.courses.length }} 筆</span>
                  <StatusBadge v-if="historyAttentionCount(segment.courses)" tone="warning">{{ historyAttentionCount(segment.courses) }} 筆需留意</StatusBadge>
                </button>
              </div>
              <div
                v-if="expandedHistoryGroups.has(historySegmentKey(group.key, segment.key))"
                :id="historyGroupPanelId(group.key, segment.key)"
                class="history-section__body" role="list"
              >
                <div v-for="hc in segment.courses" :key="hc.id" class="history-course-card tw:min-w-0 tw:border-0 tw:border-t tw:border-solid tw:border-border tw:px-4 tw:py-4 tw:md:px-5" role="listitem" :data-contract-id="hc.id">
                  <div class="history-course-card__header tw:mb-3 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1.5">
                    <span :class="['history-course-card__subject', factRow.value]">{{ getSubjectLabel(hc.subject) }}</span>
                    <span class="history-course-card__class-type tw:text-tpl-caption tw:whitespace-nowrap tw:text-tpl-secondary">{{ classTypeLabel(hc.class_type) }}</span>
                    <StatusBadge v-if="isPackageMember(hc)" tone="neutral" :title="hc.PackageName || '多科方案'">方案</StatusBadge>
                    <StatusBadge v-if="effectiveClosedReason(hc) === 'converted_trial'" tone="success">已轉正式</StatusBadge>
                    <StatusBadge v-else-if="effectiveClosedReason(hc) === 'waived'" tone="success">歷史 · {{ WAIVED_LABEL }}</StatusBadge>
                    <StatusBadge v-else-if="closedPaymentState(hc) === 'pending'" tone="danger">{{ ENDED_PENDING_LABEL }}</StatusBadge>
                    <StatusBadge v-else-if="closedPaymentState(hc) === 'unknown'" tone="neutral">{{ PAYMENT_STATUS_LOADING_LABEL }}</StatusBadge>
                    <template v-else-if="closedPaymentState(hc) !== 'review'">
                      <StatusBadge v-if="closedPaymentState(hc) === 'settled' || effectiveClosedReason(hc) === 'settled' || effectiveClosedReason(hc) === 'contract_amended'" tone="success">已結算</StatusBadge>
                      <StatusBadge v-else tone="neutral">已完課</StatusBadge>
                    </template>
                  </div>
                  <CoursePaymentReviewNotice v-if="closedPaymentState(hc) === 'review'" :course="hc" @review="openClosedCoursePaymentReview" />
                  <CourseUsageReviewNotice v-if="hc.usage_balance_status === 'review_required'" :course="hc" class="tw:mb-3" @sessions="openUsageReviewSessions(hc)" @ledger="openLedgerForCourse(hc)" />
                  <dl :class="['history-course-card__details', HISTORY_FACT_GRID]">
                    <div><dt :class="factRow.label">開課</dt><dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']">{{ contractStartDate(hc) || '未填' }}</dd></div>
                    <div><dt :class="factRow.label">老師</dt><dd :class="[factRow.value, 'tw:m-0']">{{ hc.teacher_name || '—' }}</dd></div>
                    <div class="tw:col-span-2 tw:md:col-span-1"><dt :class="factRow.label">費用</dt><dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']">${{ totalPrice(hc) }}（{{ getRateUnitDisplayLabel(hc) }} ${{ sessionPrice(hc) }}）</dd></div>
                    <div class="tw:col-span-2 tw:md:col-span-1"><dt :class="factRow.label">堂數</dt><dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']"><template v-if="isPackageMember(hc)"><span class="tw:block">已上 {{ getCompletedSessionCount(hc) }} 堂</span><span class="tw:block">方案共用 {{ getPackageTotalSessions(hc) }} 堂</span></template><template v-else-if="isMonthlySummaryCourse(hc)">{{ monthlyLessonLabel(hc) }}</template><template v-else>已上 {{ getCompletedSessionCount(hc) }}<template v-if="isSessionMode(hc)"> / 購買 {{ getPurchasedSessions(hc) }}</template> 堂</template></dd></div>
                    <div v-if="hc.last_paid_at"><dt :class="factRow.label">繳費</dt><dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']">{{ hc.last_paid_at }}</dd></div>
                  </dl>
                  <div class="history-course-card__actions tw:mt-3 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <button
                      v-if="canMakeupClosedCourse(hc)"
                      type="button"
                      :class="[rowAction.primary, 'btn-history-makeup']"
                      :data-testid="`history-course-makeup-${hc.id}`"
                      @click.stop="openQuickAddSessionModal(hc)"
                    >補課／補登</button>
                    <button type="button" :class="[rowAction.secondary, 'btn-toggle']" :aria-expanded="expandedDates.has(hc.id)" @click="toggleDates(hc)">
                      {{ expandedDates.has(hc.id) ? '收起詳情' : '查看詳情' }}
                    </button>
                    <div class="action-menu-wrapper">
                      <button
                        :ref="(el) => setActionMenuTrigger(hc.id, el)"
                        :class="['action-menu-trigger', rowAction.secondary]"
                        @click.stop="toggleActionMenu(hc.id)"
                        @keydown="handleActionMenuKeydown(hc.id, $event)"
                        title="其他歷史課程操作"
                        aria-haspopup="menu"
                        :aria-expanded="activeActionMenu === hc.id"
                      >更多 ▾</button>
                      <div v-if="activeActionMenu === hc.id" :ref="(el) => setActionMenu(hc.id, el)" class="action-dropdown" role="menu" aria-label="其他歷史課程操作" @click.stop @keydown="handleActionMenuKeydown(hc.id, $event)">
                        <p class="action-section-label">課程與帳務</p>
                        <button class="action-dropdown-item" role="menuitem" @click="navigateToStudentCourse(hc); closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">edit</span> 編輯</button>
                        <button class="action-dropdown-item" role="menuitem" title="在這裡打開學生帳務" @click="openTuitionLedger(hc); closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">receipt_long</span> 在這裡看帳務</button>
                        <button v-if="canMakeupClosedCourse(hc)" class="action-dropdown-item" role="menuitem" @click="openQuickAddSessionModal(hc); closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">event_repeat</span> 補課／補登</button>
                        <button v-if="canSubjectCredit(hc)" class="action-dropdown-item" role="menuitem" @click="openSubjectCredit(hc); closeActionMenu()">跨科轉用與紀錄</button>
                        <button
                          v-if="courseHistoryReason(hc) === 'completed'"
                          class="action-dropdown-item action-dropdown-renew"
                          role="menuitem"
                          title="從這期已完課課程建立下一期；既有課程與帳務紀錄不會變更"
                          @click="openCommercialPurchaseEntry(hc); closeActionMenu()"
                        ><span class="material-symbols-outlined action-icon" aria-hidden="true">shopping_cart</span> {{ purchaseActionLabel(hc) }}</button>
                        <button class="action-dropdown-item" role="menuitem" @click="duplicateCourseForTeacher(hc); closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">content_copy</span> {{ DUAL_TEACHER_COPY_LABEL }}</button>
                        <p class="action-section-label">狀態管理</p>
                        <button v-if="hc.status === 'inactive' && hc.closed_reason !== 'waived'" class="action-dropdown-item action-dropdown-resume" role="menuitem" @click="requestCoursePause(hc); closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">play_circle</span> 恢復課程</button>
                        <button v-if="canWaiveClosed(hc)" class="action-dropdown-item" role="menuitem" :data-testid="`course-waive-${hc.id}`" @click="openWaive(hc, group); closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">money_off</span> 改成「{{ WAIVED_LABEL }}」</button>
                        <button v-if="effectiveClosedReason(hc) === 'contract_amended'" class="action-dropdown-item" role="menuitem" @click="runRowAction(hc, 'contract-revert'); closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">undo</span> 撤銷調整</button>
                        <hr class="action-dropdown-divider" />
                        <p class="action-section-label action-section-label--danger">危險操作</p>
                        <button v-if="effectiveClosedReason(hc) !== 'waived'" class="action-dropdown-item action-dropdown-danger" role="menuitem" @click="confirmDeleteTarget = hc; closeActionMenu()"><span class="material-symbols-outlined action-icon" aria-hidden="true">delete</span> 刪除課程</button>
                      </div>
                    </div>
                  </div>
                  <div v-if="expandedDates.has(hc.id)" class="history-course-card__dates tw:mt-3 tw:border-0 tw:border-t tw:border-solid tw:border-border tw:pt-3">
                    <div class="detail-panel tw:rounded-2xl">
                      <div class="dates-panel">
                        <div class="dates-panel-heading">
                          <strong :id="`course-usage-session-heading-${hc.id}`" class="dates-panel-title" tabindex="-1">上課日期（{{ courseSessionSummaryText(hc) }}）</strong>
                          <button v-if="monthlySummaryState(hc)?.status === 'error'" type="button" class="small primary" @click.stop="refreshMonthlySummary(hc)">重新載入出席</button>
                        </div>
                        <div v-if="primarySessionUnits(hc).length > 0" class="dates-chip-grid">
                          <span
                            v-for="u in primarySessionUnits(hc)"
                            :key="sessionRowKey(u)"
                            :class="['date-chip', getSessionStateClass(hc, (u.date || '').slice(0,10), u.id)]"
                            :title="getSessionTooltip(hc, (u.date || '').slice(0,10), u.id)"
                          >
                            <template v-if="getSessionNumber(hc, (u.date || '').slice(0,10), u.id)"><span class="chip-seq">第{{ getSessionNumber(hc, (u.date || '').slice(0,10), u.id) }}堂</span></template><span class="chip-date">{{ formatSessionChipDate(u) }}</span><template v-if="getSessionStateLabel(hc, (u.date || '').slice(0,10), u.id)"><span class="chip-state">{{ getSessionStateLabel(hc, (u.date || '').slice(0,10), u.id) }}</span></template><template v-if="u.beforeContractStart"><span class="chip-state chip-state--outside" title="這堂課的日期早於合約開始日，已歸到這份合約">合約期間外</span></template>
                          </span>
                        </div>
                        <span v-else class="hint">無排課資料</span>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
            </template>
          </div>
          <div
            v-if="expandedStudentGroups.has(group.key) && studentGroupTab(group.key) === 'billing'"
            :id="studentGroupPanelId(group.key, 'billing')"
            class="table-wrap group-table-wrap student-billing-wrap tw:max-lg:max-h-none!"
            role="tabpanel"
            tabindex="0"
            :aria-labelledby="studentGroupTabId(group.key, 'billing')"
          >
            <div v-if="studentBillingState[group.key]?.loading" :class="['student-billing-state', BILLING_STATE, 'tw:text-tpl-secondary']">載入帳務中…</div>
            <div v-else-if="studentBillingState[group.key]?.error" :class="['student-billing-state student-billing-error', BILLING_STATE, toneText.danger]" role="alert">
              {{ studentBillingState[group.key].error }}
            </div>
            <div v-else class="student-billing-content">
              <div v-if="studentBillingState[group.key]?.ledgerSummary" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-x-4 tw:gap-y-3 tw:border-b tw:border-border tw:px-5 tw:py-3 tw:text-tpl-body tw:text-tpl-secondary" role="status">
                <div class="tw:grid tw:min-w-0 tw:gap-0.5">
                  <strong class="tw:text-tpl-body tw:font-semibold tw:text-foreground">學生歷史帳務</strong>
                  <span v-if="Number(studentBillingState[group.key].ledgerSummary.outstanding_total || 0) > 0" class="tw:text-pretty">
                    <span :class="[toneText.danger, 'tw:font-semibold tw:tabular-nums']">尚有未繳 ${{ formatMoney(studentBillingState[group.key].ledgerSummary.outstanding_total) }}</span>；各期帳務仍保留在原期間。
                  </span>
                  <span v-else class="tw:text-pretty">目前沒有未繳帳務；各期帳務仍保留在原期間。</span>
                </div>
                <button
                  v-if="shouldShowPaymentAction(studentBillingAnchorCourse(group))"
                  type="button"
                  :class="rowAction.primary"
                  @click="onPaymentNextAction(studentBillingAnchorCourse(group))"
                >{{ paymentNextActionLabel(studentBillingAnchorCourse(group)) }}</button>
              </div>
              <div v-if="hasMixedPackagePaymentStatuses(group.key)" :id="`student-billing-note-${group.key}`" role="note" :class="['student-billing-note tw:flex tw:items-start tw:gap-2 tw:border-b tw:border-border tw:bg-[var(--ds-warning-wash)] tw:px-5 tw:py-3 tw:text-left tw:text-tpl-caption tw:text-pretty', toneText.warning]">
                <span class="material-symbols-outlined tw:text-tpl-body" aria-hidden="true">info</span>
                <span>共用方案的繳費狀態按科目分開顯示；請以每一列狀態為準。「{{ REPORT_STATUS_LABELS.pending }}」的項目請前往帳務中心確認。</span>
              </div>
            <table :class="['student-billing-table tw:w-full tw:lg:min-w-[640px] tw:border-collapse', dataTable.table, dataTable.stackTable]" aria-label="帳務資料" :aria-describedby="hasMixedPackagePaymentStatuses(group.key) ? `student-billing-note-${group.key}` : undefined">
              <thead :class="dataTable.stackHead">
                <tr>
                  <th scope="col" :class="[dataTable.head, BILLING_HEAD, 'tw:pl-5']">科目</th>
                  <th scope="col" :class="[dataTable.head, BILLING_HEAD]">合約／期間</th>
                  <th scope="col" :class="[dataTable.head, BILLING_HEAD]">繳費</th>
                  <th scope="col" :class="[dataTable.head, BILLING_HEAD]">最近回報</th>
                  <th scope="col" :class="[dataTable.head, BILLING_HEAD]">收據</th>
                  <th scope="col" :class="[dataTable.head, BILLING_HEAD, 'tw:pr-5']"><span class="tw:sr-only">操作</span></th>
                </tr>
              </thead>
              <tbody :class="dataTable.stackBody">
                <tr v-if="!(studentBillingState[group.key]?.rows || []).length" :class="dataTable.stackRow">
                  <td colspan="6" :class="['student-billing-state', BILLING_STATE, 'tw:text-tpl-secondary', dataTable.stackWide]">此學生目前沒有課程可對帳</td>
                </tr>
                <tr v-for="row in (studentBillingState[group.key]?.rows || [])" :key="row.course.id"             :class="['tw:hover:bg-muted/60', dataTable.stackRow]">
                  <td :class="[dataTable.cell, dataTable.stackCell, 'tw:min-w-[8em] tw:pl-5']">
                    <span class="tw:block tw:font-semibold">{{ getSubjectLabel(row.course.subject) }}</span>
                    <span v-if="row.sharedMonthlyBill" data-testid="billing-amount" :class="dataTable.amountEstimate">{{ row.sharedMonthlyBill.isEstimate ? '已併入共用預估學費' : '已併入共用帳單' }}</span>
                    <span v-else-if="isEstimateBillingRow(row)" data-testid="billing-amount" :class="dataTable.amountEstimate">預估學費<template v-if="currentInvoiceForBillingRow(row)"> ${{ formatMoney(currentInvoiceForBillingRow(row).total_amount ?? 0) }}</template></span>
                    <span v-else-if="currentInvoiceForBillingRow(row)" data-testid="billing-amount" :class="dataTable.amount">應繳 ${{ formatMoney(currentInvoiceForBillingRow(row).total_amount ?? 0) }}</span>
                    <span v-else data-testid="billing-amount" :class="dataTable.amountPending">應繳：待開單</span>
                    <span v-if="!row.sharedMonthlyBill && !currentInvoiceForBillingRow(row) && (row.course.Charge ?? row.course.charge) != null" data-testid="billing-amount" :class="dataTable.amountEstimate">估算 ${{ formatMoney(row.course.Charge ?? row.course.charge) }}</span>
                  </td>
                  <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide]" data-testid="billing-contract-period">
                    <span :class="dataTable.stackLabel">合約／期間</span>
                    <div :class="dataTable.fact">{{ formatCourseRef(row.course.id) }}</div>
                    <div data-testid="billing-contract-period-range" :class="[dataTable.sub, 'tw:tabular-nums']"><template v-for="(part, pi) in billingPeriodParts(row.course)" :key="pi"><template v-if="pi"> ~ </template><span :class="dataTable.fact">{{ part }}</span></template></div>
                  </td>
                  <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackBeside]">
                    <StatusBadge v-if="isEstimateBillingRow(row)" tone="neutral">預估學費</StatusBadge>
                    <StatusBadge v-else-if="row.sharedMonthlyBill" tone="neutral">依共用帳單</StatusBadge>
                    <StatusBadge
                      v-else
                      :tone="paymentStatusTone(row.course)"
                      :class="['payment-status-badge', { 'payment-status-badge--short': paymentStatusChipText(row.course) !== paymentStatusButtonLabel(row.course) }, 'tw:max-w-full tw:cursor-default', paymentStatusChipText(row.course).length <= PAYMENT_CHIP_NOWRAP_MAX ? 'tw:whitespace-nowrap' : 'tw:whitespace-normal tw:text-left']"
                      role="status"
                      :title="paymentStatusHelpTitle(row.course)"
                      :aria-label="paymentStatusButtonLabel(row.course)"
                    >{{ paymentStatusChipText(row.course) }}</StatusBadge>
                  </td>
                  <td :class="[dataTable.cell, dataTable.stackCell, 'tw:min-w-[7em] tw:tabular-nums']">
                    <span :class="dataTable.stackLabel">最近回報</span>
                    <div v-if="row.reports?.[0]" class="tw:block tw:text-tpl-caption tw:text-foreground">
                      <span :class="dataTable.fact">{{ row.reports[0].payment_date || '—' }}</span>
                      · <span :class="dataTable.fact">{{ reportStatusLabel(row.reports[0].status) }}</span>
                      <template v-if="row.reports[0].account_last5"> · <span :class="dataTable.fact">{{ row.reports[0].account_last5 }}</span></template>
                    </div>
                    <span v-else :class="dataTable.sub">尚無回報</span>
                  </td>
                  <td :class="[dataTable.cell, dataTable.stackCell, 'tw:min-w-[7em] tw:2xl:min-w-[11em]']">
                    <span :class="dataTable.stackLabel">收據</span>
                    <span v-if="row.reports?.some((r) => r.status === 'confirmed')" :class="dataTable.sub">可開收據</span>
                    <span v-else :class="dataTable.sub">核對入帳後才能開收據</span>
                  </td>
                  <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:pr-5']">
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                      <button
                        v-if="showsBillingRowPaymentNotice(row, group)"
                        :class="[rowAction.secondary, 'btn-payment-slip', 'tw:max-lg:hidden']"
                        data-testid="billing-payment-slip-action"
                        type="button"
                        title="產生繳費單"
                        @click="openPaymentSlip(row.course)"
                      >繳費單</button>
                      <button :class="[rowAction.secondary, 'btn-invoices', 'tw:max-lg:hidden']" type="button" title="在這裡打開學生帳務" @click="openTuitionLedger(row.course)">在這裡看帳務</button>
                      <span v-if="billingLeadCourse(row, group)" :class="[dataTable.sub, 'tw:max-w-[22rem] tw:max-lg:order-last tw:max-lg:max-w-none tw:max-lg:basis-full']" data-testid="billing-package-follower">
                        <template v-if="!row.sharedMonthlyBill">共用方案是一筆款項，</template>請在「{{ getSubjectLabel(billingLeadCourse(row, group).subject) }}」那列<template v-if="row.sharedMonthlyBill?.isEstimate">的帳務查看預估學費</template><template v-else>處理繳費單與繳費回報</template>
                      </span>
                      <button v-else-if="billingPrimaryIsNext(row, group)" :class="[rowAction.primary, 'tw:max-lg:hidden']" type="button" @click="onPaymentNextAction(row.course)">{{ paymentNextActionLabel(row.course) }}</button>
                      <!-- Under 1024px (PAGE_TEMPLATE §5 rule 9): one primary action, the rest in the 更多 menu. Same breakpoint as the stacked row (CSS only). -->
                      <button
                        v-if="billingPrimaryIsNext(row, group)"
                        :class="[rowAction.primary, 'billing-stacked-primary tw:lg:hidden tw:min-w-0 tw:flex-1 tw:md:min-w-48 tw:md:flex-none']"
                        type="button"
                        @click="onPaymentNextAction(row.course)"
                      >{{ paymentNextActionLabel(row.course) }}</button>
                      <button
                        v-else
                        :class="[rowAction.primary, 'btn-invoices billing-stacked-primary tw:lg:hidden tw:min-w-0 tw:flex-1 tw:md:min-w-48 tw:md:flex-none']"
                        type="button"
                        @click="openTuitionLedger(row.course)"
                      >在這裡看帳務</button>
                      <ActionMenu
                        v-if="billingMenuGroups(row, group).length"
                        :groups="billingMenuGroups(row, group)"
                        :label="`${getSubjectLabel(row.course.subject)} 的更多帳務操作`"
                        :trigger-class="`action-menu-trigger tw:lg:hidden ${rowAction.menu}`"
                        @select="(id) => runBillingMenu(id, row)"
                      />
                      <span v-if="isTutoringBillingAnomaly(row.course)" :class="['tw:text-tpl-caption tw:font-semibold tw:max-lg:basis-full', toneText.danger]" role="alert">帳務資料需修正，請由主任檢查帳務中心。</span>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
            </div>
          </div>
        </SectionCard>
      </div>
      <SectionCard v-else class="course-empty">
        <div class="tw:flex tw:flex-col tw:items-center tw:gap-3 tw:px-5 tw:py-12 tw:text-center">
          <span class="material-symbols-outlined empty-icon" aria-hidden="true">menu_book</span>
          <p class="empty-title tw:m-0 tw:text-tpl-list tw:font-bold tw:text-balance">目前尚無課程資料</p>
          <p class="empty-desc tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">請在「學生管理」為學生建立課程。</p>
          <Button type="button" :class="control.page" data-testid="empty-state-goto-students" @click="emit('navigate', 'students')">
            <span class="material-symbols-outlined" aria-hidden="true">groups</span> 前往學生管理
          </Button>
        </div>
      </SectionCard>
      <div v-if="pagination.lastPage > 1" class="pagination-bar tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-x-4 tw:gap-y-2 tw:px-1 tw:pt-4 tw:text-tpl-caption tw:text-tpl-secondary">
        <span class="pagination-info tw:tabular-nums tw:text-pretty">第 {{ (pagination.page - 1) * pagination.perPage + 1 }}–{{ Math.min(pagination.page * pagination.perPage, pagination.total) }} {{ pagination.byStudent ? '位學生' : '筆課程' }}，共 {{ pagination.total }} {{ pagination.byStudent ? '位學生' : '筆課程' }}</span>
        <div class="pagination-controls tw:flex tw:items-center tw:gap-2">
          <button :class="[rowAction.secondary, 'pagination-btn tw:disabled:cursor-default tw:disabled:opacity-40']" :disabled="pagination.page <= 1" @click="goToPage(pagination.page - 1)">‹ 上一頁</button>
          <span class="pagination-current tw:min-w-14 tw:text-center tw:font-semibold tw:tabular-nums tw:whitespace-nowrap tw:text-foreground">{{ pagination.page }} / {{ pagination.lastPage }}</span>
          <button :class="[rowAction.secondary, 'pagination-btn tw:disabled:cursor-default tw:disabled:opacity-40']" :disabled="pagination.page >= pagination.lastPage" @click="goToPage(pagination.page + 1)">下一頁 ›</button>
        </div>
      </div>
      <div v-else-if="pagination.total > 0" class="pagination-bar tw:px-1 tw:pt-4 tw:text-tpl-caption tw:text-tpl-secondary">
        <span class="pagination-info tw:tabular-nums">共 {{ pagination.total }} {{ pagination.byStudent ? '位學生' : '筆課程' }}</span>
      </div>
    </div>

    <UniversalClassScheduler
      v-if="showBackfillModal"
      title="新增課程"
      submit-label="建立課程"
      :branch-id="props.branchId"
      :branch-name="currentBranchName"
      :partner-campuses="partnerCampuses"
      :students="schedulerStudents"
      :teachers="schedulerTeachers"
      :rooms="rooms"
      :initial-student-id="schedulerInitialStudentId"
      :initial-teacher-id="schedulerInitialTeacherId"
      :allow-package-mode="true"
      :reload-courses="loadCourses"
      :mode="schedulerMode"
      @cancel="showBackfillModal = false"
      @success="handleUniversalBackfillSuccess"
      @duplicate-course="handleSchedulerDuplicateCM"
    />

    <CourseManager
      :inert="courseEditSaving" :aria-busy="courseEditSaving"
      v-if="courseManagerOpen && courseManagerCourse"
      v-show="!ledgerOpen"
      :course="courseManagerCourse" :tab="courseManagerTab" :focus-fallback="focusCourseListAfterDrawerClose"
      :session-focus-id="courseManagerSessionFocusId"
      :session-focus-loading="sessionFocusLoad !== null"
      :student-name="courseManagerCourse.student_name || ''"
      :subject-label="getSubjectLabel(courseManagerCourse.subject)"
      :class-type-label="classTypeLabel(courseManagerCourse.class_type)"
      :status-label="courseManagerStatusLabel(courseManagerCourse)"
      :schedule-summary="courseManagerScheduleSummary(courseManagerCourse)"
      :remaining-label="courseManagerRemainingLabel(courseManagerCourse)"
      :next-session-label="courseManagerNextSessionLabel(courseManagerCourse)"
      :payment-label="paymentStatusButtonLabel(courseManagerCourse)"
      :overview-needs="courseManagerOverviewNeeds(courseManagerCourse)"
      :action-model="courseManagerActionModel(courseManagerCourse)"
      :can-move-lesson="(u) => isLessonMovable(courseManagerCourse, u)"
      :unified-lesson-change="featureSubstituteV2"
      :can-preview-correction="userRole === 'super_admin'"
      :session-units="primarySessionUnits(courseManagerCourse)"
      :cancelled-units="movedOrCancelledUnits(courseManagerCourse)"
      :pending-makeups="pendingMakeupsByCourse[courseManagerCourse.id] ?? []"
      :calendar-enabled="courseSessionCalendarEnabled"
      :create-enabled="resolveCourseSessionCreateWriter(courseManagerCourse) !== 'none'"
      :show-cancelled="showCancelledSessions.has(courseManagerCourse.id)"
      :show-session-notes="showSessionNotes" :session-load-failed="sessionDataLoadFailed"
      :planning-status="planningStatusVisible(courseManagerCourse) ? planningStatusFor(courseManagerCourse) : null"
      :can-quick-add="canQuickAddSession(courseManagerCourse)"
      :is-session-mode="isSessionMode(courseManagerCourse)" :is-monthly-mode="isMonthlyMode(courseManagerCourse)"
      :is-manual-occurrence="isManualOccurrenceCourse(courseManagerCourse)"
      :purchase-label="purchaseActionLabel(courseManagerCourse)"
      :payment-notice-available="isPaymentNoticeAvailable(courseManagerCourse)"
      :can-package-preview="isSessionMode(courseManagerCourse) && !isPackageMember(courseManagerCourse)"
      :format-session-chip-date="formatSessionChipDate" :get-session-state-class="getSessionStateClass"
      :get-session-state-label="getSessionStateLabel" :get-session-number="getSessionNumber" :get-session-number-map="getSessionNumberMap"
      :session-row-key="sessionRowKey" :is-user-note="isUserNote" :format-makeup-date="formatMakeupDate"
      @close="requestCloseCourseManager" @update:tab="onCourseManagerTab" @action="onCourseManagerAction"
      :can-report="isDirectorRole(userRole)" @report="reportCurrentCourse"
      @open-session="onCourseManagerOpenSession" @move-lesson="onCourseManagerMoveLesson" @restore-cancelled="openRestoreCancelled"
      :can-restore-cancelled="canRestoreCancelled"
      @create-day="(payload) => openCourseSessionCalendarCreate(courseManagerCourse, payload)"
      @toggle-cancelled="toggleCancelledSessions(courseManagerCourse.id)" @toggle-notes="toggleSessionNotes"
    >
      <template #rebalance>
        <SharedPoolRebalanceButton
          v-if="canRebalance(courseManagerCourse)"
          :branch-id="props.branchId"
          :package-id="Number(courseManagerCourse.PackageID ?? courseManagerCourse.package_id)"
          @done="reloadCoursesQuietly()"
        />
      </template>
      <template v-if="monthlySummaryState(courseManagerCourse)?.status === 'error'" #attendance-retry="{ focus }">
        <Button
          type="button" variant="secondary" class="tw:mt-2 tw:flex tw:h-auto tw:min-h-12 tw:w-full tw:whitespace-normal tw:rounded-full tw:py-2 tw:text-tpl-body"
          @click="focus(); refreshMonthlySummary(courseManagerCourse)"
        >重新載入出席</Button>
      </template>
      <template #settings>
        <Alert v-if="editabilityLoading" tone="info" title="正在檢查課程狀態" style="margin: 0 0 14px;"><p>正在確認付款、扣堂與對帳狀態；一般欄位仍可編輯。</p></Alert>
        <Alert v-if="editabilityError" tone="warning" title="無法完成預檢" style="margin: 0 0 14px;"><p>{{ editabilityError }} 儲存時仍會由後端再次檢查。</p></Alert>
        <CourseSaveErrorAlert :error="editSaveError" :can-open="canOpenEditabilityAction" @action="openEditabilityAction" />
        <section v-if="editability?.reasons?.length" class="editability-action-panel" data-testid="course-editability-panel" aria-label="課程編輯分流">
          <div class="editability-action-panel__intro"><strong>這門課有資料不能用一般編輯改寫</strong><span>一般欄位可以繼續修改；要處理受保護資料，請從對應流程進入。</span></div>
          <div v-for="reason in editability.reasons" :key="reason.code" class="editability-action-row">
            <div class="editability-action-row__copy"><strong>{{ reason.message }}</strong><span v-if="editabilityAffectedFields.length" class="editability-action-row__fields">受保護欄位：{{ editabilityAffectedFields.join('、') }}</span><span v-if="editabilityActionDescription(reason.next_step)" class="editability-action-row__description">{{ editabilityActionDescription(reason.next_step) }}</span></div>
            <button v-if="canOpenEditabilityAction(reason.next_step)" type="button" class="ghost small editability-action-row__button" @click="openEditabilityAction(reason.next_step)">{{ editabilityActionLabel(reason.next_step) }} <span aria-hidden="true">→</span></button>
          </div>
        </section>
        <CourseEditForm ref="editFormRef" v-model="editForm" :branch-id="props.branchId" :teachers="editTeacherOptions" :rooms="editRoomOptions" :teaching-campus-options="editTeachingCampusOptions" :teaching-campus-loading="partnerEditLoading" :subjects="subjectOptions" :day-options="DAY_OPTIONS" :time-options="TIME_OPTIONS_30" :settlement-day-options="settlementDayOptions" :show-remaining="true" :schedule-only="editScheduleOnly" :package-info="editPackageInfo" :context-title="editContextTitle" :editability="editability" :payment-state-unavailable="editabilityLoading || !!editabilityError" :slot-conflicts="editSaveError?.conflicts || []" @open-billing="openEditabilityAction('void_payment')" />
        <CourseEditStatus :course="editingCourseRaw" :dirty="editFormDirty" />
        <div class="cm-settings-footer">
          <div class="cm-settings-footer__primary form-actions">
            <button type="button" class="ghost" data-testid="course-manager-settings-back" @click="leaveCourseManagerSettings">返回總覽</button>
            <button type="button" class="primary" :disabled="courseEditSaving || partnerEditLoading || editFormRef?.hasErrors || editabilityLoading" @click="submitEdit">{{ courseEditSaving ? '儲存中…' : '儲存課程設定' }}</button>
          </div>
          <p v-if="editFormRef?.hasErrors" class="form-hint" role="status">請先修正表單標示的必填欄位，再儲存課程設定。</p>
          <details class="cm-settings-more">
            <summary>其他操作</summary>
            <button type="button" class="ghost small" data-testid="course-manager-duplicate" @click="duplicateCourseForTeacher(courseManagerCourse)">{{ DUAL_TEACHER_COPY_DRAWER_LABEL }}</button>
          </details>
          <details class="cm-settings-danger" data-testid="course-manager-danger">
            <summary>危險操作</summary>
            <p class="cmw__hint" style="margin:0 0 8px;">僅限符合既有安全條件的課程。</p>
            <button type="button" class="small danger" @click="onCourseManagerAction({ name: 'delete' })">刪除課程</button>
          </details>
        </div>
      </template>
    </CourseManager>

    <!-- Edit Course dialog (shared Dialog; issue 4989 slice 7a). Overlay click never closes it (unsaved form); 取消 / Esc do. -->
    <Dialog :open="showEditModal && !courseManagerOpen && !showQuickAddSessionModal && !showCourseTransfer" @update:open="(v) => { if (!v) requestCloseEditDialog(); }">
      <DialogContent
        :show-close-button="false"
        :class="cn(sheetDialog.content, 'tw:sm:max-w-2xl')"
        data-testid="course-edit-dialog"
        :inert="courseEditSaving" :aria-busy="courseEditSaving"
        @interact-outside="(e) => e.preventDefault()"
        @escape-key-down="ignoreComposingEscape"
        @close-auto-focus="returnFocusAfterCourseEdit"
      >
        <DialogHeader :class="sheetDialog.header">
          <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">{{ editScheduleOnly ? '更改之後固定時段' : '編輯課程' }}</DialogTitle>
          <DialogDescription class="tw:sr-only">{{ editScheduleOnly ? '修改之後的固定上課日與開始時間，堂數與帳務資料保留' : '修改課程的老師、時間與付款方式後按儲存' }}</DialogDescription>
        </DialogHeader>
        <div :class="sheetDialog.body">
          <Alert v-if="editabilityLoading" tone="info" title="正在檢查課程狀態" style="margin: 0 0 14px;">
            <p>正在確認付款、扣堂與對帳狀態；一般欄位仍可編輯。</p>
          </Alert>
          <Alert v-if="editabilityError" tone="warning" title="無法完成預檢" style="margin: 0 0 14px;">
            <p>{{ editabilityError }} 儲存時仍會由後端再次檢查。</p>
          </Alert>
          <CourseSaveErrorAlert :error="editSaveError" :can-open="canOpenEditabilityAction" @action="openEditabilityAction" />
          <section v-if="editability?.reasons?.length" class="editability-action-panel" data-testid="course-editability-panel" aria-label="課程編輯分流">
            <div class="editability-action-panel__intro">
              <strong>這門課有資料不能用一般編輯改寫</strong>
              <span>一般欄位可以繼續修改；要處理受保護資料，請從對應流程進入。</span>
            </div>
            <div v-for="reason in editability.reasons" :key="reason.code" class="editability-action-row tw:max-sm:flex-col tw:max-sm:items-stretch">
              <div class="editability-action-row__copy">
                <strong>{{ reason.message }}</strong>
                <span v-if="editabilityAffectedFields.length" class="editability-action-row__fields">
                  受保護欄位：{{ editabilityAffectedFields.join('、') }}
                </span>
                <span v-if="editabilityActionDescription(reason.next_step)" class="editability-action-row__description">
                  {{ editabilityActionDescription(reason.next_step) }}
                </span>
              </div>
              <Button
                v-if="canOpenEditabilityAction(reason.next_step)"
                type="button"
                variant="outline"
                :class="cn(control.row, 'editability-action-row__button tw:text-foreground tw:max-sm:w-full')"
                @click="openEditabilityAction(reason.next_step)"
              >{{ editabilityActionLabel(reason.next_step) }} <span aria-hidden="true">→</span></Button>
            </div>
          </section>
          <div class="form-section">
            <CourseEditForm
              ref="editFormRef"
              v-model="editForm"
              :branch-id="props.branchId"
              :teachers="editTeacherOptions"
              :rooms="editRoomOptions"
              :teaching-campus-options="editTeachingCampusOptions"
              :teaching-campus-loading="partnerEditLoading"
              :subjects="subjectOptions"
              :day-options="DAY_OPTIONS"
              :time-options="TIME_OPTIONS_30"
              :settlement-day-options="settlementDayOptions"
              :show-remaining="true"
              :schedule-only="editScheduleOnly"
              :package-info="editPackageInfo"
              :context-title="editContextTitle"
              :editability="editability"
              :payment-state-unavailable="editabilityLoading || !!editabilityError"
              :slot-conflicts="editSaveError?.conflicts || []"
              @open-billing="openEditabilityAction('void_payment')"
            />
          </div>
        </div>
        <div :class="sheetDialog.footer">
          <p v-if="editFormRef?.hasErrors" class="tw:mb-2 tw:text-tpl-caption tw:text-tpl-secondary" role="status">請先修正表單標示的必填欄位，再儲存課程設定。</p>
          <CourseEditStatus :course="editingCourseRaw" :dirty="editFormDirty" />
          <DialogFooter class="tw:max-sm:flex-row">
            <Button type="button" variant="secondary" :class="cn(control.page, 'tw:max-sm:flex-1')" @click="requestCloseEditDialog">取消</Button>
            <Button type="button" :class="cn(control.page, 'tw:max-sm:flex-1')" :disabled="courseEditSaving || partnerEditLoading || editFormRef?.hasErrors || editabilityLoading" @click="submitEdit">{{ courseEditSaving ? '儲存中…' : '儲存' }}</Button>
          </DialogFooter>
        </div>
      </DialogContent>
    </Dialog>

    <!-- Read-only single-course → shared-package safety preview -->
    <PackageConversionPreviewModal
      :show="showPackageConversionPreview"
      :loading="packageConversionPreviewLoading"
      :error="packageConversionPreviewError"
      :preview="packageConversionPreview"
      :course="packageConversionPreviewCourse"
      @close="closePackageConversionPreview"
      @retry="retryPackageConversionPreview"
      @convert="continuePackageConversionFromPreview"
      @new-package="goToNewPackageFromPreview"
    />

    <ContractAdjustmentChoiceModal
      :show="showContractAdjustmentModal"
      :student-name="contractAdjustmentCourse?.student_name || ''"
      :subject="contractAdjustmentCourse?.subject_name || contractAdjustmentCourse?.subject || ''"
      :payment-status="contractAdjustmentCourse?.payment_status || ''"
      :billing-available="isBillingCorrectionStructureEligible(contractAdjustmentCourse)"
      :fixed-schedule-available="canEditPaidFixedSchedule(contractAdjustmentCourse)"
      :sibling-transfer-available="!!contractAdjustmentCourse && canSiblingTransfer(contractAdjustmentCourse)"
      @close="showContractAdjustmentModal = false"
      @choose="chooseContractAdjustment"
    />

    <ContractAmendmentRevertModal
      :show="showContractRevertModal"
      :course="contractRevertCourse"
      :preview="contractRevertPreview"
      :loading-preview="contractRevertLoading"
      :submitting="contractRevertSubmitting"
      :error-message="contractRevertError"
      @close="showContractRevertModal = false"
      @submit="submitContractRevert"
    />
    <ContractAmendmentModal
      :show="showContractAmendmentModal"
      :course="contractAmendmentCourse"
      :preview="contractAmendmentPreview"
      :loading-preview="contractAmendmentPreviewLoading"
      :submitting="contractAmendmentSubmitting"
      :error-message="contractAmendmentError"
      @close="closeContractAmendmentModal"
      @preview="previewContractAmendment"
      @submit="submitContractAmendment"
    />

    <!-- Unpaid post-deduction billing correction (shared Dialog; issue 4989 slice 7b). Outside click never closes it; Esc / 取消 ask first when a field changed. -->
    <Dialog :open="showBillingCorrectionModal" @update:open="(v) => { if (!v) requestCloseBillingCorrection(); }">
      <DialogContent
        :show-close-button="false"
        :class="cn(sheetDialog.content, 'tw:sm:max-w-lg billing-correction-modal')"
        data-testid="billing-correction-dialog"
        @interact-outside="(e) => e.preventDefault()"
        @escape-key-down="ignoreComposingEscape"
        @open-auto-focus="focusFirstDialogField"
        @close-auto-focus="focusAfterBillingCorrection"
      >
        <DialogHeader :class="sheetDialog.header">
          <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">更正未收款堂數</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:text-tpl-secondary">
            {{ billingCorrectionCourse?.student_name || '此學生' }}／{{ billingCorrectionCourse?.subject_name || billingCorrectionCourse?.subject || '課程' }}
          </DialogDescription>
        </DialogHeader>
        <div :class="cn(sheetDialog.body, 'tw:grid tw:content-start tw:gap-4')">
          <p v-if="!billingCorrectionPreview" class="billing-correction-warning tw:m-0 tw:text-tpl-body tw:text-pretty">
            僅適用於尚未收款的按堂課程。先檢視新舊堂數、金額及受影響未來堂次，再確認送出；已上課紀錄不會被刪除。
          </p>
          <Alert v-if="billingCorrectionPreview" tone="warning" title="請確認本次更正">
            <p ref="correctionSummary" tabindex="-1" class="tw:m-0 tw:tabular-nums">{{ billingCorrectionPreview.old_session_count }} → {{ billingCorrectionPreview.new_session_count }} 堂　${{ Number(billingCorrectionPreview.old_charge).toLocaleString() }} → ${{ Number(billingCorrectionPreview.new_charge).toLocaleString() }}</p>
            <p v-if="correctionEffect" class="tw:mt-1.5 tw:mb-0">{{ correctionEffect }}</p>
            <ul v-if="correctionDates.length" class="billing-correction-affected-sessions" :aria-label="correctionAdds ? '確認後新增的堂次' : '確認後將取消的未來堂次'">
              <li v-for="session in correctionDates" :key="session.session_id ?? session.session_date + session.start_time">
                <time class="tw:tabular-nums" :datetime="`${session.session_date}T${session.start_time}`">{{ formatBillingCorrectionSessionLabel({ sessionDate: session.session_date, startTime: session.start_time, endTime: session.end_time }) }}</time>
              </li>
            </ul>
          </Alert>
          <Alert v-if="billingCorrectionBlocked" tone="danger" title="還不能更正">
            <p class="tw:m-0">{{ billingCorrectionBlocked.message }}</p>
            <p v-if="billingCorrectionBlocked.hint" class="tw:mt-1.5 tw:mb-0">{{ billingCorrectionBlocked.hint }}</p>
            <ul
              v-if="billingCorrectionBlocked.affectedSessions.length"
              class="billing-correction-affected-sessions"
              :aria-label="billingCorrectionBlocked.sessionListLabel"
            >
              <li v-for="session in billingCorrectionBlocked.affectedSessions" :key="session.sessionId">
                <time class="tw:tabular-nums" :datetime="`${session.sessionDate}T${session.startTime}`">{{ formatBillingCorrectionSessionLabel(session) }}</time>
              </li>
            </ul>
            <Button
              v-if="billingCorrectionBlocked.canOpenCalendar"
              type="button"
              variant="outline"
              :class="cn(control.row, 'billing-correction-calendar-action tw:mt-3')"
              @click="openBillingCorrectionCalendar"
            >前往行事曆處理</Button>
          </Alert>
          <label :class="dialogField.label">更正後購買堂數
            <input v-model.number="billingCorrectionForm.new_session_count" :disabled="billingCorrectionSubmitting" type="number" min="1" step="1" :class="cn(dialogField.control, 'tw:tabular-nums')" />
          </label>
          <label :class="dialogField.label">更正後總費用
            <input v-model.number="billingCorrectionForm.new_charge" :disabled="billingCorrectionSubmitting" type="number" min="0" step="1" :class="cn(dialogField.control, 'tw:tabular-nums')" />
          </label>
          <p v-if="billingCorrectionExpectedCharge !== billingCorrectionForm.new_charge" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">依目前單堂費用試算：${{ billingCorrectionExpectedCharge.toLocaleString() }}</p>
          <label :class="dialogField.label">更正原因
            <textarea v-model="billingCorrectionForm.reason" :disabled="billingCorrectionSubmitting" :class="cn(dialogField.control, dialogField.textarea)" rows="3" maxlength="255" placeholder="例如：主任確認本期理化實際收 7 堂"></textarea>
          </label>
        </div>
        <div :class="sheetDialog.footer">
          <DialogFooter class="tw:max-sm:flex-row">
            <Button type="button" variant="secondary" :class="cn(control.page, 'tw:max-sm:flex-none')" :disabled="billingCorrectionSubmitting" @click="requestCloseBillingCorrection">取消</Button>
            <Button type="button" :class="cn(control.page, 'tw:max-sm:flex-1')" :disabled="billingCorrectionSubmitting" @click="submitBillingCorrection">{{ billingCorrectionSubmitting ? '處理中…' : correctionAction }}</Button>
          </DialogFooter>
        </div>
      </DialogContent>
    </Dialog>

    <Dialog :open="!!historyCourse" @update:open="v => { if (!v) historyCourse = null; }">
      <DialogContent>
        <DialogHeader>
          <DialogTitle>各期堂數</DialogTitle>
          <DialogDescription>{{ historyCourse?.student_name }} · 共用方案</DialogDescription>
        </DialogHeader>
        <PackageRenewalHistory :state="packageHistory" readonly @reload="reloadHistory" />
      </DialogContent>
    </Dialog>

    <PurchaseSessionsModal
      :show="showPurchaseModal"
      :placement="purchaseAsSheet ? 'right' : 'center'"
      :form="purchaseForm"
      :submitting="purchaseSubmitting"
      :error-message="purchaseError"
      :is-package-mode="isPackageMember(purchaseCourse)"
      :is-trial-mode="purchaseCourse?.class_type === 'trial'"
      :history="packageHistory"
      @reload="purchaseError = ''; purchaseForm.sessions = ''; reloadHistory()"
      @close="!purchaseSubmitting && (showPurchaseModal = false)"
      @submit="submitPurchaseSessions"
    />

    <RenewMonthlyModal
      :show="showRenewMonthlyModal"
      :form="renewMonthlyForm"
      :submitting="renewMonthlySubmitting"
      :warnings="renewMonthlyWarnings"
      @close="closeRenewMonthlyModal"
      @preview-change="refreshRenewMonthlyPreview"
      @submit="submitRenewMonthly"
    />

    <CourseTransferModal
      :show="showCourseTransfer"
      :course-id="editingId"
      :subjects="subjectOptions"
      :teachers="editTeacherOptions"
      :prefill="courseTransferPrefill"
      @close="showCourseTransfer = false; courseTransferPrefill = null"
      @done="onCourseTransferDone"
    />
    <SubjectCreditTransferModal :show="!!subjectCreditCourse" :course="subjectCreditCourse || {}" @close="subjectCreditCourse = null" @changed="loadCourses()" />
    <SiblingTransferModal
      :show="!!siblingTransferCourse"
      :course-id="siblingTransferCourse?.id"
      :own-student-id="siblingTransferCourse?.student_id ?? siblingTransferCourse?.StudentID"
      :branch-id="props.branchId"
      :subjects="subjectOptions"
      :teachers="teachers"
      @close="siblingTransferCourse = null"
      @done="onSiblingTransferDone"
    />
    <TransferSessionsModal
      :show="showTransferSessionsModal"
      :source-course="transferSessionsCourse"
      :student-name="transferSessionsCourse?.student_name || ''"
      :subject="transferSessionsCourse?.subject_name || transferSessionsCourse?.subject || ''"
      :sessions="transferSessionsSessionOptions"
      :target-courses="transferTargetCourses"
      :target-courses-loading="transferTargetCoursesLoading"
      :submitting="transferSessionsSubmitting"
      :error-message="transferSessionsError"
      :error-next-actions="transferSessionsNextActions"
      @close="!transferSessionsSubmitting && (showTransferSessionsModal = false)"
      @open-billing="openTransferBillingNextStep"
      @open-target-purchase="openTransferTargetPurchase"
      @submit="submitTransferSessions"
    />

    <EnrollmentConflictDecisionModal
      :show="showDuplicateInterceptModal"
      :attempted-payment-type="String(interceptOriginalPayload?.payment_type || '')"
      :conflicts="duplicateConflicts"
      :class-type="interceptPendingClassType"
      :submitting="forceSubmitting"
      :subject-label-fn="getSubjectLabel"
      @cancel="showDuplicateInterceptModal = false"
      @purchase="interceptGoToPurchaseCM"
      @manual-session="interceptOpenManualSessionCM"
      @decision="onEnrollmentConflictDecision"
    />

    <QuickAddSessionModal
      ref="quickAddSessionModal"
      :show="showQuickAddSessionModal"
      :form="quickAddSessionForm"
      :time-options="TIME_OPTIONS_30"
      :conflict="quickAddConflict"
      :billing-notice="quickAddBillingNotice"
      :checking="quickAddChecking"
      :saving="quickAddSaving"
      @close-auto-focus="returnFocusAfterQuickAdd"
      @close="closeQuickAddSessionModal"
      @submit="submitQuickAddSession"
      @check="runQuickAddCheck"
      @view-history="viewQuickAddHistory"
      @renew="renewFromQuickAdd"
    />

    <MonthlyCorrectionPreviewModal :show="monthlyCorrectionShow" :candidates="monthlyCorrectionCandidates" :form="monthlyCorrectionForm" :preview="monthlyCorrectionPreview"
      :blocked="monthlyCorrectionBlocked" :loading="monthlyCorrectionLoading" :error="monthlyCorrectionError" @close="closeMonthlyCorrection" @check="checkMonthlyCorrection" @invalidate="invalidateMonthlyCorrection" />
    <ManualSessionModal
      :show="showManualSessionModal"
      :course="manualSessionCourse"
      :form="manualSessionForm"
      :result="manualSessionCheck"
      :shared-lessons="manualPackageLinks"
      :lookup-state="packageLookup"
      @review-shared="reviewSharedCourse"
      :checking="manualSessionChecking"
      :submitting="manualSessionSubmitting"
      :is-monthly="isMonthlyMode(manualSessionCourse)"
      :can-backfill="manualSessionCourse?.status !== 'inactive'"
      :today="todayYmd"
      @close="closeManualSessionModal"
      @check="runManualSessionCheck"
      @submit="submitManualSession"
      @booked="onBatchBooked"
      @edit-course="editManualSessionCourse"
      @view-history="viewManualSessionHistory"
      @backfill="backfillFromManualSession"
      @next-period="selectNextMonthlyContract"
      @open-course="openConflictBlockerCourse"
    />

    <!-- 轉成多科共用 (shared Dialog; issue 4989 slice 7b). Same close rules as 更正未收款堂數. The 建立共用方案？ question opens above it and takes focus. -->
    <Dialog :open="showPackageConversionModal" @update:open="(v) => { if (!v) requestClosePackageConversion(); }">
      <DialogContent
        :show-close-button="false"
        :class="cn(sheetDialog.content, 'tw:sm:max-w-lg')"
        data-testid="package-conversion-dialog"
        @interact-outside="(e) => e.preventDefault()"
        @escape-key-down="ignoreComposingEscape"
        @open-auto-focus="focusFirstDialogField"
        @close-auto-focus="(e) => returnFocusToCourseRow(e, packageConversionCourse)"
      >
        <DialogHeader :class="sheetDialog.header">
          <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">轉成多科共用</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty">原合約、已上課與帳務紀錄會保留；只有未使用堂數會放入共用池，不會重新收費。</DialogDescription>
        </DialogHeader>
        <div :class="cn(sheetDialog.body, 'tw:grid tw:content-start tw:gap-4')">
          <div class="tw:grid tw:gap-1 tw:rounded-2xl tw:bg-[var(--ds-info-wash)] tw:p-4 tw:text-tpl-caption tw:text-foreground">
            <strong>{{ packageConversionCourse?.student_name || '學生' }}／{{ packageConversionCourse?.subject_name || packageConversionCourse?.subject || '目前科目' }}</strong>
            <span class="tw:text-tpl-secondary tw:tabular-nums">總堂數 {{ getPurchasedSessions(packageConversionCourse) }} 堂</span>
            <span class="tw:text-tpl-secondary tw:tabular-nums">已上 {{ getUsedSessions(packageConversionCourse) ?? '—' }} 堂</span>
            <span class="tw:text-tpl-secondary tw:tabular-nums">可共用 {{ displayRemainingSessions(packageConversionCourse) ?? '—' }} 堂</span>
          </div>
          <label :class="dialogField.label">方案名稱
            <input v-model="packageConversionForm.name" type="text" maxlength="128" placeholder="例如：學生多科共用方案" :class="dialogField.control" />
          </label>
          <label :class="dialogField.label">加入第二科目
            <select v-model="packageConversionForm.subject_name" :class="dialogField.control">
              <option value="">請選擇科目</option>
              <option v-for="subject in packageConversionSubjects" :key="String(subject.id ?? subject.value)" :value="subject.label || subject.value">{{ subject.label || subject.value }}</option>
            </select>
          </label>
          <label :class="dialogField.label">第二科目老師
            <select v-model="packageConversionForm.teacher_id" :class="dialogField.control">
              <option value="">請選擇老師</option>
              <option v-for="teacher in teachers" :key="teacher.id" :value="String(teacher.id)">{{ teacher.username || teacher.name || teacher.Name || `老師 #${teacher.id}` }}</option>
            </select>
          </label>
        </div>
        <div :class="sheetDialog.footer">
          <DialogFooter class="tw:max-sm:flex-row">
            <Button type="button" variant="secondary" :class="cn(control.page, 'tw:max-sm:flex-none')" :disabled="packageConversionSubmitting" @click="requestClosePackageConversion">取消</Button>
            <Button type="button" :class="cn(control.page, 'tw:max-sm:flex-1')" :disabled="packageConversionSubmitting" @click="submitPackageConversion">{{ packageConversionSubmitting ? '建立中…' : '確認建立共用方案' }}</Button>
          </DialogFooter>
        </div>
      </DialogContent>
    </Dialog>

    <LeaveModal
      :show="showLeaveModal"
      :form="leaveForm"
      :session-options="leaveSessionOptions"
      :is-retro-leave="isSelectedRetroLeave"
      :day-label="dayLabel"
      :impact-preview="leaveImpactPreview"
      :preview-ready="leavePreviewReady" :preview-loading="leaveCascadePlanLoading"
      :preview-error="leavePreviewError" :submitting="leaveSubmitting"
      @retry-preview="refreshLeaveCascadePreview"
      @navigate="showLeaveModal = false; emit('navigate', $event)"
      @close="!leaveSubmitting && (showLeaveModal = false)"
      @submit="submitLeave"
    />

    <BulkLeaveModal
      :show="showBulkLeaveModal"
      :form="bulkLeaveForm"
      :result="bulkLeaveResult"
      :submitting="bulkLeaveSubmitting"
      :impact-preview="bulkLeaveImpactPreview"
      :courses="courses"
      @close="showBulkLeaveModal = false; bulkLeaveResult = null"
      @submit="submitBulkLeave"
      @shift="shiftSkippedBulkLeave"
    />

    <RescheduleModal
      :show="showRescheduleModal"
      :form="rescheduleForm"
      :session-options="rescheduleSessionOptions"
      :time-options="TIME_OPTIONS_30"
      :makeup-loading="makeupLoading"
      :day-label="dayLabel"
      :day-of-week-from-date="dayOfWeekFromDate"
      :compute-end-time="computeEndTime"
      :error="rescheduleError"
      :submitting="rescheduleSubmitting"
      @close="showRescheduleModal = false"
      @submit="submitReschedule"
      @query-makeup="fetchMakeupSlots"
    />

    <MakeupSlotsModal
      :show="showMakeupSlotsModal"
      :student-name="rescheduleForm.student_name"
      :subject="rescheduleForm.subject"
      :date-range="makeupDateRange"
      :loading="makeupLoading"
      :slots-grouped="makeupSlotsGrouped"
      :day-label="dayLabel"
      @close="showMakeupSlotsModal = false"
      @select="selectMakeupSlot"
      @update:date-range="makeupDateRange = $event"
      @refresh="fetchMakeupSlots"
    />

    <SessionEditModal
      :show="showSessionEditModal"
      :form="sessionEditForm"
      :mode="sessionEditMode"
      :submitting="sessionEditSubmitting || (changingLesson && lessonEdit.saving)"
      :lesson-edit="changingLesson ? lessonEdit : null"
      :time-options="TIME_OPTIONS_30"
      :today-ymd="todayYmd"
      :makeup-loading="makeupLoading"
      :teachers="teachers"
      :feature-substitute-v2="featureSubstituteV2"
      :lesson-picker="lessonPickerView"
      @pick-lesson="pickLesson"
      @close="closeSessionEdit"
      @set-mode="sessionEditMode = $event"
      @status-change="doStatusChange"
      @start-retro-leave="startRetroLeave"
      @do-retro-leave="doRetroLeave"
      @start-reschedule="startSessionReschedule"
      @do-reschedule="changingLesson ? lessonEdit.submit() : doSessionReschedule()"
      @fetch-makeup="fetchMakeupSlotsForEdit"
      @start-substitute="startSubstitute"
      @do-substitute="doSubstitute"
      @open-substitute-v2="openSubstituteV2FromEdit"
      @start-edit-note-time="startEditNoteTime"
      @do-edit-note-time="doEditNoteTime"
      @open-course="openConflictBlockerCourse"
    />

    <!-- 預排日期／暫停中 chip question (shared Dialog; issue 4989 slice 7b). Esc and an outside click close it, like the old overlay. -->
    <Dialog :open="!!chipActionDialog" @update:open="(v) => { if (!v) closeChipActionDialog(); }">
      <DialogContent :show-close-button="false" class="tw:sm:max-w-sm" data-testid="chip-action-dialog" @close-auto-focus="focusQuickAddOnHandoff">
        <DialogHeader class="tw:text-left">
          <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">{{ chipActionDialog?.title }}</DialogTitle>
          <DialogDescription class="tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty">{{ chipActionDialog?.message }}</DialogDescription>
        </DialogHeader>
        <p v-if="chipActionDialog?.meta" class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:tabular-nums">{{ chipActionDialog.meta }}</p>
        <DialogFooter class="tw:max-sm:flex-row">
          <Button v-if="chipActionDialog?.secondaryLabel !== ''" type="button" variant="secondary" :class="cn(control.page, 'tw:max-sm:flex-none')" @click="closeChipActionDialog">{{ chipActionDialog?.secondaryLabel || '關閉' }}</Button>
          <Button type="button" :class="cn(control.page, 'tw:max-sm:flex-1')" :disabled="chipActionDialog?.busy" @click="confirmChipActionDialog">
            {{ chipActionDialog?.busy ? '載入中…' : (chipActionDialog?.primaryLabel || '確定') }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- PRD 9c058f19：卡片式代課選擇器 + ToastWithUndo（與 SmartCalendar 共用元件） -->
    <SubstituteTeacherPickerModal
      v-if="featureSubstituteV2"
      ref="substituteV2PickerRef"
      v-model="showSubstituteV2Modal"
      :context="substituteV2Context"
      :teachers="teachersForPicker"
      :branch-name-map="branchNameMap"
      :fetch-availability="fetchTeacherAvailability"
      @submit="onSubstituteV2Submit"
    >
      <template #meta-extra><LessonPickerSelect :picker="lessonPickerView" @pick="pickLesson" /></template>
    </SubstituteTeacherPickerModal>
    <ToastWithUndo ref="toastRef" />

    <PaymentSlipModal
      :show="paymentSlipOpen"
      :student-class-id="paymentSlipStudentClassId"
      @close="closePaymentSlip"
    />

    <AccountingLedgerModal
      :show="ledgerOpen"
      :student-class-id="ledgerStudentClassId"
      :initial-action="ledgerInitialAction"
      :sheet-entry="ledgerSheetEntry"
      :branch-id="props.branchId"
      @close="closeCourseLedger"
      @changed="reloadCoursesQuietly"
    />

    <WaiveCourseDialog :course="waiveTarget" @close="waiveTarget = null" @waived="onCourseWaived" />
    <RestoreCancelledSessionDialog :unit="restoreCancelledUnit" @close="restoreCancelledUnit = null" @restored="onCancelledRestored" />

    <Dialog :open="!!pauseConfirmTarget" @update:open="(v) => { if (!v && !pauseConfirmSubmitting) pauseConfirmTarget = null; }">
      <DialogContent :show-close-button="false" class="tw:sm:max-w-sm" data-testid="pause-confirm-dialog" @escape-key-down="ignoreComposingEscape" @interact-outside="(e) => pauseConfirmSubmitting && e.preventDefault()" @open-auto-focus="(e) => { e.preventDefault(); pauseCancelBtn?.$el?.focus(); }">
        <DialogHeader class="tw:text-left">
          <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">{{ pauseConfirmIsResume ? '恢復課程？' : '暫停課程？' }}</DialogTitle>
          <DialogDescription class="tw:sr-only">確認後會立即更新課程狀態</DialogDescription>
        </DialogHeader>
  <template v-if="pauseConfirmTarget">
          <p class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">{{ pauseConfirmTarget.student_name || '學生' }} — {{ getSubjectLabel(pauseConfirmTarget.subject) }}</p>
          <div class="tw:grid tw:gap-2 tw:rounded-2xl tw:border tw:border-border tw:bg-muted tw:p-4">
            <p class="tw:m-0 tw:text-tpl-body tw:font-semibold">{{ pauseConfirmIsResume ? '恢復後的影響' : '暫停後的影響' }}</p>
            <ul class="tw:m-0 tw:grid tw:list-disc tw:gap-1 tw:pl-5 tw:text-tpl-caption tw:text-tpl-secondary">
              <li v-for="item in pauseConfirmImpacts" :key="item">{{ item }}</li>
            </ul>
            <label v-if="!pauseConfirmIsResume" class="tw:mt-2 tw:flex tw:min-h-11 tw:cursor-pointer tw:items-start tw:gap-3 tw:text-tpl-caption tw:text-foreground">
              <input v-model="pauseCancelRemaining" type="checkbox" class="tw:mt-0.5 tw:size-5 tw:shrink-0" />
              <span>取消剩餘未上排課（建議勾選；不勾選則只暫停課程、堂次仍留在行事曆）</span>
            </label>
            <label v-if="pauseConfirmIsResume && userRole === 'super_admin'" :class="cn(dialogField.label, 'tw:mt-2 tw:text-tpl-caption')">
              如果是誤結案，寫下原因才能恢復（會留紀錄）
              <textarea v-model="pauseReopenReason" rows="2" maxlength="500" placeholder="例如：主任誤按結束課程" :class="cn(dialogField.control, dialogField.textarea)"></textarea>
            </label>
          </div>
        </template>
        <DialogFooter>
          <Button ref="pauseCancelBtn" type="button" variant="secondary" :class="control.page" :disabled="pauseConfirmSubmitting" @click="pauseConfirmTarget = null">取消</Button>
          <Button type="button" :class="cn(control.page, { 'btn-resume-primary': pauseConfirmIsResume })" :disabled="pauseConfirmSubmitting" @click="confirmCoursePause">
            {{ pauseConfirmSubmitting ? '處理中…' : (pauseConfirmIsResume ? '恢復課程' : '暫停課程') }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- Delete Confirm Modal (FR-013) -->
    <Dialog :open="!!confirmDeleteTarget" @update:open="(v) => { if (!v && !deleteCourseSubmitting) confirmDeleteTarget = null; }">
      <DialogContent :show-close-button="false" class="tw:sm:max-w-sm" data-testid="delete-course-dialog" @interact-outside="(e) => deleteCourseSubmitting && e.preventDefault()" @open-auto-focus="(e) => { e.preventDefault(); deleteCancelBtn?.$el?.focus(); }">
        <DialogHeader class="tw:text-left">
          <DialogTitle id="delete-course-title" class="tw:text-tpl-list tw:font-bold tw:text-balance">{{ deleteHistoryBlocked ? '這門課需要保留紀錄' : `刪除${confirmDeleteTarget ? (confirmDeleteTarget.subject_name || getSubjectLabel(confirmDeleteTarget.subject)) : ''}？` }}</DialogTitle>
          <DialogDescription class="tw:sr-only">{{ deleteHistoryBlocked ? '上課與帳務紀錄會保留' : '刪除後無法復原' }}</DialogDescription>
        </DialogHeader>
  <template v-if="confirmDeleteTarget">
          <p class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">
            {{ confirmDeleteTarget.subject_name || confirmDeleteTarget.subject }}<template v-if="confirmDeleteTarget.student_name"> — {{ confirmDeleteTarget.student_name }}</template>
          </p>
          <p v-if="deleteCourseError" class="tw:m-0 tw:text-tpl-body tw:text-pretty" role="alert" data-testid="delete-course-refusal">{{ deleteCourseError.message }}</p>
          <p v-if="deleteCourseError?.code === 'course_has_history'" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">結束課程會取消未來排課，已上課與收款紀錄仍保留；沒收的錢不會自動免除。</p>
          <p v-else-if="deleteHistoryBlocked" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">若已轉約，請先核對新舊課的堂數和款項。</p>
          <p v-else class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-[var(--ds-danger-text)]">刪除後無法復原，所有堂次紀錄將一併移除，未繳帳單會一併作廢。</p>
        </template>
        <DialogFooter>
          <Button ref="deleteCancelBtn" type="button" variant="secondary" :class="control.page" :disabled="deleteCourseSubmitting" @click="confirmDeleteTarget = null">取消</Button>
          <Button v-if="deleteCourseError?.code === 'course_has_payment_history' && canCloseCourse(confirmDeleteTarget)" type="button" variant="secondary" :class="control.page" :disabled="deleteCourseSubmitting" @click="closeAfterDeleteRefusal">結束課程（保留紀錄）</Button>
          <Button v-if="deleteCourseError?.code === 'course_has_history' && canCloseCourse(confirmDeleteTarget)" type="button" :class="control.page" :disabled="deleteCourseSubmitting" @click="closeAfterDeleteRefusal">結束課程（保留紀錄）</Button>
          <Button v-else-if="deleteHistoryBlocked" type="button" :class="control.page" :disabled="deleteCourseSubmitting" @click="openDeleteRefusalLedger">查看帳務與紀錄</Button>
          <Button v-else type="button" variant="destructive" :class="control.page" :disabled="deleteCourseSubmitting" @click="executeDeleteCourse">
            {{ deleteCourseSubmitting ? '刪除中…' : '刪除課程' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <ConfirmDialogHost />
  </div>
</template>

<script setup>
// Autonomous delivery canary: no runtime behavior change.
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { humanizeApiErrorMessage } from '@/lib/humanizeApiErrorMessage.js';
import { fetchAllPages } from '@/lib/pagedFetchAll.js';
import { ref, computed, onMounted, onUnmounted, onActivated, onDeactivated, watch, nextTick } from 'vue';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import TextSizeToggle from '../components/TextSizeToggle.vue';
import { PageHeader, StatStrip, StatItem, SectionCard, StatusBadge, CollapsibleGroup, contractGrid, control, dataTable, factRow, pageShell, pageTabs, rowAction, surface, toneText } from '@/components/ui/page';
import { cn } from '@/lib/utils';
// Phone: the two page buttons share a row and may wrap their words instead of pushing the page sideways (320px at 大).
const phoneAction = 'tw:max-md:min-w-0 tw:max-md:flex-[1_1_9rem] tw:max-md:h-auto tw:max-md:min-h-12 tw:max-md:whitespace-normal tw:max-md:py-2';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
// Form dialogs (編輯課程, 更正未收款堂數, 轉成多科共用): a centred card from 640px up, a bottom sheet on a phone with the footer above the safe area.
const sheetDialog = {
  content: 'tw:max-h-[min(90dvh,56rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:p-0 tw:max-sm:top-auto tw:max-sm:bottom-0 tw:max-sm:max-h-[94dvh] tw:max-sm:max-w-none tw:max-sm:translate-y-0 tw:max-sm:rounded-b-none tw:max-sm:rounded-t-3xl tw:rounded-3xl',
  header: 'tw:px-5 tw:pt-5 tw:pb-3 tw:text-left',
  body: 'tw:min-h-0 tw:overflow-y-auto tw:px-5 tw:pb-4 tw:text-tpl-body',
  footer: 'tw:border-t tw:border-border tw:px-5 tw:pt-3 tw:pb-[max(0.75rem,env(safe-area-inset-bottom))]',
};
// Native fields inside those dialogs keep their elements (v-model.number, select options); only the look comes from here.
const dialogField = {
  label: 'tw:block tw:text-tpl-body tw:font-semibold tw:text-foreground',
  control: 'tw:mt-1.5 tw:block tw:h-12 tw:w-full tw:rounded-xl tw:border tw:border-input tw:bg-background tw:px-3 tw:text-[length:var(--tpl-text-body)] tw:font-normal tw:text-foreground tw:outline-none tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50',
  textarea: 'tw:h-auto tw:py-2',
};
import { ChevronRight, Focus, Info, Plus, UserSearch } from 'lucide-vue-next';
import { isCourseSettled, isPaymentNoticeStatus } from '../lib/paymentStatus.js';
import { slotSaveErrorMessage } from '../lib/scheduleDisplay.js';
import { formatCourseRef, formatCoursePeriod, courseNumberFromSearch } from '../lib/studentBillingRows.js';
import { clearRowCachesForWinningRequest, createListLoadOutcome, fallbackListRows, isCurrentListRequest } from '../lib/listRefreshState.js';
import { studentSchoolGradeLabel } from '../lib/studentSchoolGrade.js';
import { buildContractChronology, contractStartDate } from '../lib/contractChronology.js';
import { supabase } from '../supabase';
import { registerPageDiagnostics } from '../lib/pageDiagnostics';
import { buildCourseListSnapshot } from '../lib/courseListSnapshot';
import { authedFetch, getAccessToken } from '../lib/authedFetch';
import { isDirectorRole } from '../lib/roleCapabilities.js';
import { courseReportReference } from '../lib/courseReportReference.js';
import { useTransferSessions } from '../composables/course-management/useTransferSessions';
import { useContractAmendment } from '../composables/course-management/useContractAmendment';
import { useCoursePause } from '../composables/course-management/useCoursePause';
import { closeCourseNoRenew as runCloseCourseNoRenew, closedCourseHiddenNotice, createCourseCloseFlow } from '../lib/closeCourseNoRenew.js';
import { lockScroll, unlockScroll } from '../lib/useScrollLock';
import { SUBJECTS, getSubjectLabel as getSubjectText } from '../lib/constants';
import { fetchSubjectOptions } from '../lib/subjectsApi';
import { fetchClassSessions, normalizeClassSessionsPayload, sessionViewModelPatchFromApi } from '../lib/classSessionsApi';
import { getPerSessionFee, getCourseTotalFee, getRateUnitDisplayLabel } from '../lib/coursePricing';
import { courseUnitPrice, courseSaveResultTitle, billBehindFeeToast, renewalSessionPrice } from '../lib/coursePricing';
import {
  estimateMonthlyRenewalCharge,
} from '../lib/coursePricing';
import { canSubmitMonthlyRenewal } from '../lib/monthlyRenewalPreview';
import { useMonthlyRenewal } from '../composables/course-management/useMonthlyRenewal';
import { coursesWithSlotConflicts } from '../lib/slotOccupancy';
import { courseRowWarningSummary, duplicatesUsageReviewButton, usageBalanceWarningTitle } from '../lib/courseRowWarnings';
import {
  formatRenewSuccessMessage,
} from '../lib/studentClassDisplay.js';
import { createUniversalClassSchedule } from '../lib/universalSchedulerApi';
import { convertSingleCourseToPackage, previewSingleCoursePackageConversion } from '../lib/coursePackagesApi';
import { isAssignableTeacher, shouldClearTeacherSelection } from '../lib/courseTeacherOptions';
import { usePartnerCampuses, useTeachingCampusEditPickers } from '../composables/usePartnerCampuses';
import PackageRenewalHistory from '../components/course-management/PackageRenewalHistory.vue';
import { usePackageSessionChange } from '../composables/course-management/usePackageSessionChange.js';
import { packageMemberSessionSummary } from '../lib/packageSessions';
import { packageBookingAdvice } from '../lib/sharedBookingReview.js';
import { useSharedBookingReview } from '../composables/course-management/useSharedBookingReview.js';
import {
  editabilityActionDescription,
  editabilityActionLabel,
  editabilityFieldLabel,
  editabilityNextStepForError,
  editabilityNextStepLabel,
  hasUniformFixedSlotDuration,
} from '../lib/courseEditability';
import { useCourseSessionsDisplay, SESSION_CHIP_FILTERS } from '../composables/course-management/useCourseSessionsDisplay';
import { useMonthlyAttendanceSummary } from '../composables/course-management/useMonthlyAttendanceSummary';
import { isSessionModeCourse, projectedSessionLabel } from '../lib/sessionPlanningStatus';
import { useRescheduleAndMakeup } from '../composables/course-management/useRescheduleAndMakeup';
import { useSessionEditFlow } from '../composables/course-management/useSessionEditFlow';
import { lessonPickerKey, useCourseRowActions } from '../composables/course-management/useCourseRowActions';
import ActionMenu from '../components/ActionMenu.vue';
import { courseLessonCountLabel, monthlyReviewCount } from '../lib/courseLessonCountLabel.js';
import ConfirmDialogHost from '../components/course-management/ConfirmDialogHost.vue';
import SharedPoolRebalanceButton from '../components/course-management/SharedPoolRebalanceButton.vue';
import RestoreCancelledSessionDialog from '../components/course-management/RestoreCancelledSessionDialog.vue';
import { isVisibleCancelledSession } from '../lib/sessionOccurrenceFilter.js';
import { askConfirm, useScopedConfirm } from '../composables/useConfirmDialog';
import { ignoreComposingEscape, useEditDialogCloseGuard } from '../composables/course-management/useEditDialogCloseGuard';
import { focusFirstDialogField } from '../composables/course-management/dialogFocus';
import LessonPickerSelect from '../components/course-management/LessonPickerSelect.vue';
import CourseEditStatus from '../components/CourseEditStatus.vue';
import CourseEditForm from '../components/CourseEditForm.vue';
import { Alert } from '@/components/ui/alert';
import { Skeleton } from '@/components/ui/skeleton';
import PackageConversionPreviewModal from '../components/course-management/PackageConversionPreviewModal.vue';
import UniversalClassScheduler from '../components/UniversalClassScheduler.vue';
import EnrollmentConflictDecisionModal from '../components/EnrollmentConflictDecisionModal.vue';
import { buildForceOverrideFields, findCourseForPurchase, normalizeDuplicateConflicts } from '../lib/enrollmentConflictDecision';
import { isPendingWorkflowStatus } from '../lib/exceptionWorkflowFocus.js';
import MonthlyCorrectionPreviewModal from '../components/course-management/MonthlyCorrectionPreviewModal.vue';
import { useMonthlyCorrectionPreview } from '../composables/course-management/useMonthlyCorrectionPreview.js';
import { loadNextMonthlyContract } from '../lib/nextMonthlyContract.js';
import {
  REPORT_STATUS_LABELS, closedReason as effectiveClosedReason, classificationUnknown, isClosedReason, courseHistoryReason, isActiveCourse, isCourseManagementHistory, isLowRemaining, isMonthlyPaymentType, isPackageMember, TUITION_STATUS_CONFIG, ENDED_PENDING_LABEL, WAIVED_LABEL, coursePaymentBadge, coursePaymentStatusTone, shortPaymentLabel, isLegacyPaidFlagOnly, LEGACY_FLAG_ACTION_HELP,
  ownRemainingSessions, poolTotalSessions, closedPaymentState, canWaiveClosedCourse, canMakeupClosedCourse, PAYMENT_STATUS_LOADING_LABEL, sharedMonthlyBillForRow, sharedPackageBillingLead,
} from '../lib/courseMoneyState.js';
import { nextManualSessionDate } from '../lib/manualSessionDate.js';
import {
  buildBillingCorrectionBlockedState,
  formatBillingCorrectionSessionLabel,
} from '../lib/billingCorrectionUx.js';
import { renewalAssignment, renewalTimeError, submitRenewalBatch } from '../lib/renewalBatch';
import PurchaseSessionsModal from '../components/course-management/PurchaseSessionsModal.vue';
import RenewMonthlyModal from '../components/course-management/RenewMonthlyModal.vue';
import TransferSessionsModal from '../components/course-management/TransferSessionsModal.vue';
import CourseTransferModal from '../components/course-management/CourseTransferModal.vue';
import SiblingTransferModal from '../components/course-management/SiblingTransferModal.vue';
import SubjectCreditTransferModal from '../components/course-management/SubjectCreditTransferModal.vue';
import { transferPrefillFromBlockedEdit } from '../lib/courseTransferPrefill.js';
import CourseSaveErrorAlert from '../components/course-management/CourseSaveErrorAlert.vue';
import CoursePaymentReviewNotice from '../components/course-management/CoursePaymentReviewNotice.vue';
import ContractAdjustmentChoiceModal from '../components/course-management/ContractAdjustmentChoiceModal.vue';
import { RENEW_LESSONS_LABEL } from '../lib/courseIntent.js';
import { DUAL_TEACHER_COPY_DRAWER_LABEL, DUAL_TEACHER_COPY_LABEL, dualTeacherCopyNotice } from '../lib/courseIntent.js';
import ContractAmendmentModal from '../components/course-management/ContractAmendmentModal.vue';
import ContractAmendmentRevertModal from '../components/course-management/ContractAmendmentRevertModal.vue';
import QuickAddSessionModal from '../components/course-management/QuickAddSessionModal.vue';
import ManualSessionModal from '../components/course-management/ManualSessionModal.vue';
import CourseSessionCalendar from '../components/course-management/CourseSessionCalendar.vue';
import CourseManager from '../components/course-management/CourseManager.vue';
import CourseUsageReviewNotice from '../components/course-management/CourseUsageReviewNotice.vue';
import {
  isCourseSessionCalendarEnabled,
  resolveCourseSessionCreateWriter,
} from '../composables/course-management/useCourseSessionCalendar.js';
import perfFlags from '../lib/perfFlags.js';
import LeaveModal from '../components/course-management/LeaveModal.vue';
import { previewSuccessorLeave, applySuccessorLeave, successorImpactItems, leaveWithRenewalShift } from '../lib/leaveSuccessorShift.js';
import BulkLeaveModal from '../components/course-management/BulkLeaveModal.vue';
import RescheduleModal from '../components/course-management/RescheduleModal.vue';
import MakeupSlotsModal from '../components/course-management/MakeupSlotsModal.vue';
import SessionEditModal from '../components/course-management/SessionEditModal.vue';
import SubstituteTeacherPickerModal from '../components/substitute/SubstituteTeacherPickerModal.vue';
import PaymentSlipModal from '../components/PaymentSlipModal.vue';
import AccountingLedgerModal from '../components/AccountingLedgerModal.vue';
import WaiveCourseDialog from '../components/tuition/WaiveCourseDialog.vue';
import ToastWithUndo from '../components/substitute/ToastWithUndo.vue';
import {
  buildStudentsCommercialNav,
} from '../lib/authoritativeMutationRoutes.js';
import { useExistingLessonReview } from '../composables/useExistingLessonReview';
import { useLessonChange } from '../composables/calendar/useLessonChange';
import { fetchTeacherAvailability, fetchTeachersAvailability, substitutionUndo } from '../lib/substituteApi.js';
import { trialTargetPayload } from '../lib/trialTarget.js';
import { listExceptionWorkflows } from '../api';
import { trackedFetch } from '../lib/loadingBar';
import { isUserNote } from '../lib/sessionNoteDisplay';
import {
  buildCourseLeaveDeepLink,
  pendingLeaveSessionLabel,
  pendingLeaveStatusLabel,
} from '../lib/courseLeaveWorkflowDisplay.js';

// PRD 9c058f19 — 代課流程 UX 優化旗標；env 為字串，需解析。
// 與 SmartCalendar.vue 對齊：預設開啟（'1'），設為 '0' 回退舊版 <select> 模式。
const FEATURE_SUBSTITUTE_V2 = ((import.meta?.env?.VITE_FEATURE_SUBSTITUTE_V2 ?? '1') + '') !== '0';

const DAY_OPTIONS = [
  { value: 1, label: '一' }, { value: 2, label: '二' }, { value: 3, label: '三' },
  { value: 4, label: '四' }, { value: 5, label: '五' }, { value: 6, label: '六' },
  { value: 7, label: '日' },
];
const getPackageTotalSessions = (course) => poolTotalSessions(course, { fallbackToPurchased: true });
// 時間以半小時為單位：07:00 ~ 22:30
const TIME_OPTIONS_30 = (() => {
  const opts = [];
  for (let h = 7; h <= 22; h++) {
    opts.push(`${String(h).padStart(2, '0')}:00`);
    if (h < 22) opts.push(`${String(h).padStart(2, '0')}:30`);
  }
  return opts;
})();
function computeEndTime(startTime, durationHours) {
  if (!startTime || durationHours == null) return '';
  const [h, m] = startTime.split(':').map(Number);
  const totalMins = (h * 60 + (m || 0)) + durationHours * 60;
  const endH = Math.floor(totalMins / 60) % 24;
  const endM = totalMins % 60;
  return `${String(endH).padStart(2, '0')}:${String(endM).padStart(2, '0')}`;
}
function normalizeTo30Min(timeStr) {
  if (!timeStr) return '16:00';
  const [h, m] = timeStr.split(':').map(Number);
  const totalMins = h * 60 + (m || 0);
  const rounded = Math.round(totalMins / 30) * 30;
  const nh = Math.floor(rounded / 60) % 24;
  const nm = rounded % 60;
  return `${String(nh).padStart(2, '0')}:${String(nm).padStart(2, '0')}`;
}
/** 由 YYYY-MM-DD 取得星期幾，1=週一 … 7=週日 */
function dayOfWeekFromDate(ymd) {
  if (!ymd) return 1;
  const d = new Date(ymd + 'T12:00:00');
  const n = d.getDay();
  return n === 0 ? 7 : n;
}
function toYmd(date) {
  if (!date) return '';
  // eslint-disable-next-line no-restricted-syntax -- offset-shifted so UTC fields equal the browser-local calendar day of a picked Date, not "now"
  return new Date(date.getTime() - (date.getTimezoneOffset() * 60000)).toISOString().slice(0, 10);
}
function addDays(ymd, days) {
  const d = new Date(ymd + 'T12:00:00');
  d.setDate(d.getDate() + days);
  return toYmd(d);
}

const props = defineProps({
  branchId: [String, Number],
  userRole: { type: String, default: '' },
  initialTeacherId: [String, Number],
  initialStudentId: [String, Number],
  initialCourseId: [String, Number],
  initialStudentName: { type: String, default: '' },
  initialCourseIntent: { type: String, default: '' },
  initialLessonSlot: { type: Object, default: null },
  initialSessionId: { type: Number, default: null },
});
const emit = defineEmits(['clear-initial-teacher', 'clear-initial-student', 'navigate']);

// 課程查找 C-PR5 (PRD D2): the student's billing opens in place (the ledger panel), not on another page: paying, confirming
// a report and voiding all happen inside it.
const openTuitionLedger = (course) => openLedgerForCourse(course);
const goToTuitionBilling = openTuitionLedger;
const openClosedCoursePaymentReview = () => emit('navigate', { target: 'tuition-collect', intent: 'settled' });
// In-app #398: 「登記收款」 opens the entry form for that course, with the ledger behind it.
// In-app #490: a director sees 補登收款 on a legacy-paid row and the ledger opens straight into the back-fill form.
const isDirectorLegacyRow = (course) => isLegacyPaidFlagOnly(course) && isDirectorRole(props.userRole);
const onPaymentNextAction = (course) => openLedgerForCourse(course, !course?.id ? null
  : isDirectorLegacyRow(course) ? 'legacy-backfill'
  : paymentBadge(course).nextAction === 'report_payment' ? 'record' : null);

const goToStudentsCommercial = (course, intent = 'edit') => {
  emit('navigate', buildStudentsCommercialNav(course, { intent }));
};

// in-app #352/#415: closing stays in 課程查找 and only runs the normal list reload. If the current
// filter hides the closed course, a notice offers to switch 課程狀態 to 「全部」 (no injected rows).
const closedCourseNotice = ref(null);
async function runCloseCourseInPlace(course) {
  closedCourseNotice.value = null;
  let pendingReconciliation = false;
  let reloadResult;
  const closed = await runCloseCourseNoRenew({
    course,
    studentName: course?.student_name || course?.student?.name,
    getRemainingSessions: ownRemainingSessions,
    getSubjectLabel,
    isCourseSettled,
    reloadCourses: async () => (reloadResult = await loadCourses(pagination.value.page)),
    onClosed: ({ pendingReconciliation: pending }) => { pendingReconciliation = pending; },
    confirmImpl: (message, opts) => askConfirm({ message, ...opts }),
  });
  // Only a reload that won describes the list on screen; a failed or superseded one sets no notice (Codex r4290114672).
  if (closed && reloadResult?.ok === true) {
    closedCourseNotice.value = closedCourseHiddenNotice({ course, courses: courses.value, courseStatus: filters.value.course_status, pendingReconciliation });
  }
  return closed;
}
const courseCloseFlow = createCourseCloseFlow({
  closeCourse: runCloseCourseInPlace,
  getDrawerCourse: () => (courseManagerOpen.value ? courseManagerCourse.value : null),
  closeDrawer: () => closeCourseManager(),
});
function closeCourseInPlace(course) {
  return courseCloseFlow.close(course);
}
function showClosedCourseUnderAllStatuses() {
  closedCourseNotice.value = null;
  filters.value.course_status = '';
  loadCourses(1);
}

const courses = ref([]);
// Set by loadCourses itself, so every caller (close, pause/resume, filters) gets the hint (Codex r4290041474).
const listRefreshFailed = ref(false);
const courseListOutcome = createListLoadOutcome(listRefreshFailed);
const pendingConvertTrialId = ref(0);
// in-app #382: calendar sends a just-created manual course here to schedule its first lesson.
const pendingManualSessionId = ref(0);
let pendingLesson = null; // 寒假加課: { quickAdd, slot }, the window and the date and time already chosen
// in-app #342: calendar 「看全部堂次」 opens this course's 排課與堂次 tab.
const pendingLessonsCourseId = ref(0);
const pendingLessonSessionId = ref(null);
const courseNavigationError = ref('');
const handoffNarrowedList = ref(false);
let restoreAfterSharedReview = false;
const convertTrialStudentId = ref(null);
const coursesLoading = ref(true); // 首次載入完成前顯示骨架，避免「0 位學生」假空狀態
let courseLoadRequestId = 0;
const allStudents = ref([]);
const teachers = ref([]);

const subjectOptions = ref([...SUBJECTS]);

async function loadSubjects() {
  try {
    const opts = await fetchSubjectOptions({ branchId: props.branchId });
    if (opts.length > 0) subjectOptions.value = opts;
  } catch { /* keep defaults */ }
}
const schedulerStudents = computed(() => (
  (allStudents.value || []).map((s) => ({
    id: Number(s?.id ?? 0),
    name: s?.name || `#${s?.id ?? ''}`,
  })).filter((s) => Number.isFinite(s.id) && s.id > 0)
));
const schedulerTeachers = computed(() => (
  (teachers.value || []).map((t) => ({
    id: Number(t?.id ?? 0),
    name: t?.username || t?.name || t?.Name || `#${t?.id ?? ''}`,
  })).filter((t) => Number.isFinite(t.id) && t.id > 0)
));
const filters = ref({ name: '', class_type: '', teacher_name: '', teacher_id: '', course_status: '' });
const trustStudentId = ref(0);
const pagination = ref({ page: 1, lastPage: 1, total: 0, perPage: 50 });
const creationSuccessBanner = ref(null);
let creationBannerTimer = null;
function showCreationBanner(msg) {
  creationSuccessBanner.value = msg;
  if (creationBannerTimer) clearTimeout(creationBannerTimer);
  creationBannerTimer = setTimeout(() => { creationSuccessBanner.value = null; }, 6000);
}
const pendingLeaveWorkflows = ref([]);
const pendingLeaveLoading = ref(false);
const pendingLeaveError = ref('');
const pendingLeaveLoaded = ref(false);
const pendingLeavePreview = computed(() => pendingLeaveWorkflows.value.slice(0, 3));

function openPendingLeaveWorkflow(workflow) {
  emit('navigate', buildCourseLeaveDeepLink(workflow));
}

async function loadPendingLeaveWorkflows(token) {
  if (!props.branchId || !token) {
    pendingLeaveLoaded.value = true;
    return;
  }
  pendingLeaveLoading.value = true;
  pendingLeaveError.value = '';
  try {
    const rows = await listExceptionWorkflows(token, { branchId: props.branchId, type: 'student_leave' });
    pendingLeaveWorkflows.value = rows
      .filter((row) => isPendingWorkflowStatus(row?.status))
      .sort((a, b) => String(a?.due_at || a?.created_at || '').localeCompare(String(b?.due_at || b?.created_at || '')));
  } catch (e) {
    pendingLeaveWorkflows.value = [];
    pendingLeaveError.value = e?.message || '家長請假待辦載入失敗';
  } finally {
    pendingLeaveLoading.value = false;
    pendingLeaveLoaded.value = true;
  }
}

const completedSessionDatesByCourse = ref({});
const sessionsByCourse = ref({});
const classSessionsByCourse = sessionsByCourse;
const sessionDataLoadFailed = ref(false);
const expandedStudentGroups = ref(new Set());
const focusedStudentKey = ref(null);
const focusStudent = (group, e) => {
  e.stopPropagation();
  if (focusedStudentKey.value === group.key) {
    focusedStudentKey.value = null;
  } else {
    focusedStudentKey.value = group.key;
    const next = new Set(expandedStudentGroups.value);
    next.add(group.key);
    expandedStudentGroups.value = next;
  }
};
// One owner flag: the page holds the body lock only while it is focused AND visible (KeepAlive, Codex P2 on #4894).
let pageVisible = true;
let ownsScrollLock = false;
function syncScrollLock() {
  const want = pageVisible && !!focusedStudentKey.value;
  if (want && !ownsScrollLock) { lockScroll(); ownsScrollLock = true; }
  else if (!want && ownsScrollLock) { unlockScroll(); ownsScrollLock = false; }
}
watch(focusedStudentKey, syncScrollLock);
// An explicit jump (student, teacher, dashboard drill-down) replaces the kept-alive page's old filters and focus,
// as a fresh mount did; ordinary page switches keep them (Codex P2s on #4894).
function applyExplicitNav(patch) {
  filters.value = { name: '', class_type: '', teacher_name: '', teacher_id: '', course_status: '', ...patch };
  focusedStudentKey.value = null;
  trustStudentId.value = 0;
  restoreAfterSharedReview = false;
}
const visibleGroups = computed(() =>
  focusedStudentKey.value
    ? groupedCourses.value.filter((g) => g.key === focusedStudentKey.value)
    : groupedCourses.value
);

const {
  expandedDates, toggleDates: toggleSessionDates, rememberSessionDates, sessions, sessionUnits, primarySessionUnits, filteredSessionUnits, upcomingSessionPreview, allSessionUnits, cancelledSessionCount, movedOrCancelledUnits, sessionRowKey, getSessionNumber, getSessionNumberMap, countNonLeaveSessions, effectiveSessionCount, leaveSessionCount,
  getSessionPlanningStatus, canMaterializeProjectedSession,
  getCourseSessionRows, getSessionRowsForDate, getSessionRowById, getSessionDisplayRow,
  getSessionState, getSessionStateLabel, getSessionStateClass, getSessionTooltip,
  getCourseCompletedDates, getCompletedSessionCount, isCompletedDate, displaySessions,
  isSessionMode, getPurchasedSessions, getRawRemainingSessions, getUsedSessions, displayRemainingSessions,
  formatAttendanceTooltipTime, updateLocalSessionRow,
  ensureCompletedSessionDatesLoaded, reloadCourseSessions, loadClassSessionsForCourses, loadEffectiveSessionDates,
  LEAVE_STATUSES, ATTENDED_SESSION_STATUSES,
} = useCourseSessionsDisplay({
  sessionsByCourse: classSessionsByCourse, completedSessionDatesByCourse,
  fetchClassSessionsFn: fetchClassSessions, supabase,
  branchId: computed(() => props.branchId),
  courseListRevision: () => courseLoadRequestId,
});

// Keep the expanded summary aligned with the table's backend entitlement
// numbers. Package members still show their own attended rows; the shared pool
// usage is rendered separately by packageMemberSessionSummary.
const sessionSummaryCount = (course) => isPackageMember(course)
  ? getCompletedSessionCount(course)
  : getUsedSessions(course);

// A monthly summary is based on a complete per-course materialized read, not
// entitlement fields or the date-limited list used for the visible chips.
const monthlySummary = useMonthlyAttendanceSummary({ getToken: getAccessToken });
const isMonthlySummaryCourse = (course) => !isPackageMember(course) && !isSessionModeCourse(course);
const monthlySummaryState = (course) => isMonthlySummaryCourse(course)
  ? monthlySummary.states.value[monthlySummary.keyFor(props.branchId, course?.id)]
  : null;
const monthlyLessonLabel = (course, detail = false) => {
  const state = monthlySummaryState(course);
  if (state?.status === 'ready') {
    return detail ? packageMemberSessionSummary(course, { completed: state.count, cancelled: state.cancelled }).text
      : courseLessonCountLabel({ completed: state.count });
  }
  const count = state?.count ?? monthlyReviewCount(course.monthly_payment?.session_review);
  if (!state && !detail) return courseLessonCountLabel({ completed: count });
  if (state?.status === 'error') {
    if (!detail) return '出席待確認';
    return count == null ? '出席資料無法載入' : `更新失敗（上次已上 ${count} 堂）`;
  }
  return !detail || count == null ? '出席載入中' : `更新中（上次已上 ${count} 堂）`;
};
const listLessonLabel = (course) => isMonthlySummaryCourse(course)
  ? monthlyLessonLabel(course)
  : courseLessonCountLabel({ isSession: isSessionMode(course), remaining: displayRemainingSessions(course), completed: getCompletedSessionCount(course) });
const courseSessionSummaryText = (course) => isMonthlySummaryCourse(course)
  ? monthlyLessonLabel(course, true)
  : packageMemberSessionSummary(course, { completed: sessionSummaryCount(course), cancelled: cancelledSessionCount(course) }).text;
const watchedMonthly = new Map();
let watchedMonthlyBranch = props.branchId;
// On open or retry, feed both views from the same complete read. Changes to the
// resulting date cache must not trigger a second request for the same snapshot.
function refreshMonthlySummary(course, withDates = true) {
  const branch = props.branchId;
  const id = course.id;
  const key = monthlySummary.keyFor(branch, id);
  const readRows = () => sessionsByCourse.value?.[String(id)];
  const snapshot = { course, rows: readRows() };
  watchedMonthly.set(key, snapshot);
  return monthlySummary.refresh(branch, id, withDates ? (rows) => {
    if (branch !== props.branchId || !expandedDates.value.has(id)
      || watchedMonthly.get(key) !== snapshot || readRows() !== snapshot.rows) return;
    rememberSessionDates(String(id), rows);
    snapshot.rows = readRows();
  } : undefined);
}
const toggleDates = (course) => toggleSessionDates(course, isMonthlySummaryCourse(course) ? refreshMonthlySummary : undefined);

watch([expandedDates, sessionsByCourse, courses, () => props.branchId, coursesLoading], ([openIds, rowsByCourse, courseRows, branch, loading]) => {
  if (branch !== watchedMonthlyBranch || loading) {
    monthlySummary.clear();
    watchedMonthly.clear();
    watchedMonthlyBranch = branch;
    if (loading) return;
  }
  const current = new Set();
  for (const course of courseRows) {
    if (!openIds.has(course.id) || !isMonthlySummaryCourse(course)) continue;
    const key = monthlySummary.keyFor(branch, course.id);
    const rows = rowsByCourse?.[String(course.id)];
    current.add(key);
    const previous = watchedMonthly.get(key);
    if (!previous || previous.rows !== rows || previous.course !== course) refreshMonthlySummary(course, false);
  }
  for (const key of watchedMonthly.keys()) {
    if (current.has(key)) continue;
    monthlySummary.cancel(key);
    watchedMonthly.delete(key);
  }
});

function planningStatusFor(course) {
  return getSessionPlanningStatus(course, { sessionLoadFailed: false });
}

function planningStatusVisible(course) {
  if (sessionDataLoadFailed.value) return false;
  const status = planningStatusFor(course);
  return !!(status && status.code !== 'healthy' && status.severity && status.severity !== 'none');
}

function projectedChipTitle(course, unit) {
  if (!unit?.isProjected) {
    return getSessionTooltip(course, String(unit?.date || '').slice(0, 10), unit?.id);
  }
  if (canMaterializeProjectedSession(course)) {
    return `${projectedSessionLabel(unit.date)}日期（月結固定時段）；點擊後建立正式堂次並開啟編輯`;
  }
  return `${projectedSessionLabel(unit.date)}日期（尚未建立正式堂次）；點擊後可手動補排`;
}

async function retryLoadCourseSessions(course) {
  // Global load failure: retry the whole visible course list.
  // Single-course miss path uses the resolve dialog + reloadCourseSessions instead.
  if (sessionDataLoadFailed.value) {
    try {
      const token = await getAccessToken();
      if (!token) return;
      const ok = await loadClassSessionsForCourses(courses.value, token);
      if (ok !== false) {
        const effectiveSessionsOk = await loadEffectiveSessionDates(courses.value, token);
        if (effectiveSessionsOk !== false) sessionDataLoadFailed.value = false;
      }
    } catch (_) { /* keep failed flag */ }
    return;
  }
  await reloadCourseSessions(course);
}

/** Format a session unit into a readable chip label: "04/11（六）15:00–17:00" */
const DAY_LABELS = ['日', '一', '二', '三', '四', '五', '六'];
function formatSessionChipDate(u) {
  const dateStr = String(u?.date || '').slice(0, 10);
  if (!dateStr) return '—';
  const [, mm, dd] = dateStr.split('-');
  const dow = DAY_LABELS[new Date(`${dateStr}T12:00:00`).getDay()] ?? '';
  const base = `${mm}/${dd}（${dow}）`;
  const start = String(u?.startTime || '').slice(0, 5);
  const end = String(u?.endTime || '').slice(0, 5);
  if (start && end) return `${base} ${start}–${end}`;
  if (start) return `${base} ${start}`;
  return base;
}

// Bulk Holiday Leave
const showBulkLeaveModal = ref(false);
const bulkLeaveSubmitting = ref(false);
const bulkLeaveResult = ref(null);
const bulkLeaveForm = ref({ start_date: '', end_date: '' });
const bulkLeaveImpactPreview = computed(() => {
  const start = bulkLeaveForm.value.start_date;
  const end = bulkLeaveForm.value.end_date;
  if (!start || !end) return null;
  const startDate = new Date(`${start}T00:00:00`);
  const endDate = new Date(`${end}T00:00:00`);
  const days = Number.isFinite(startDate.getTime()) && Number.isFinite(endDate.getTime())
    ? Math.max(1, Math.round((endDate - startDate) / 86400000) + 1)
    : 1;
  return {
    title: '批次請假送出前確認',
    summary: `將掃描 ${start} 至 ${end}（共 ${days} 天）的可請假堂次。`,
    items: [
      '系統會逐堂標記請假並於尾端補堂（未來既有日期不變），無法只靠前端一次復原',
      '已有核准評量、已取消、已請假的堂次會被略過',
      '送出後請查看略過清單，必要時改用單堂補請假處理',
    ],
  };
});

// Backfill (aligned with edit form fields)
const showBackfillModal = ref(false);
/** Preset for UniversalClassScheduler when opened from this page */
const schedulerInitialStudentId = ref('');
// Same scheduler and flow as 學生管理 (mode 'create'); 'backfill' stays for 複製課程 (雙師).
const schedulerMode = ref('backfill');
const schedulerInitialTeacherId = ref('');
const backfillForm = ref({
  student_id: '', subject: 'Math', teacher_id: '', class_type: 'one_on_one',
  rate_per_30min: 500, duration_hours: 2,
  payment_type: 'session', sessions_purchased: 8, sessions_used: 0,
  settlement_day: null, monthly_sessions: null,
  days_of_week: [],
  start_time: '16:00', end_time: '18:00',
  room_id: null, memo: ''
});
const backfillSelectedDates = ref([]);
const backfillCalendarMonth = ref(new Date(new Date().getFullYear(), new Date().getMonth(), 1));
const backfillCsvInputRef = ref(null);
const backfillImporting = ref(false);
// Re-read the clock when the kept-alive page is shown again (bumped in onActivated), or it goes stale overnight.
const clockTick = ref(0);
const todayYmd = computed(() => (clockTick.value, toYmd(new Date())));
const backfillRemainingSessions = computed(() => {
  const purchased = Math.max(0, Number(backfillForm.value.sessions_purchased) || 0);
  return Math.max(0, purchased - backfillSelectedDates.value.length);
});
const backfillCalendarTitle = computed(() =>
  new Intl.DateTimeFormat('zh-TW', { year: 'numeric', month: 'long' }).format(backfillCalendarMonth.value)
);
const backfillCalendarCells = computed(() => {
  const monthStart = new Date(backfillCalendarMonth.value.getFullYear(), backfillCalendarMonth.value.getMonth(), 1);
  const firstWeekday = monthStart.getDay() === 0 ? 7 : monthStart.getDay();
  const gridStart = new Date(monthStart);
  gridStart.setDate(monthStart.getDate() - (firstWeekday - 1));
  const selectedSet = new Set(backfillSelectedDates.value);
  const cells = [];
  for (let i = 0; i < 42; i++) {
    const d = new Date(gridStart);
    d.setDate(gridStart.getDate() + i);
    const ymd = toYmd(d);
    const inCurrentMonth = d.getMonth() === monthStart.getMonth();
    const disabled = ymd > todayYmd.value;
    cells.push({
      ymd,
      day: d.getDate(),
      inCurrentMonth,
      disabled,
      selected: selectedSet.has(ymd),
    });
  }
  return cells;
});
function resetBackfillDatePicker() {
  backfillSelectedDates.value = [];
  backfillCalendarMonth.value = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
}
function shiftBackfillCalendarMonth(delta) {
  const base = backfillCalendarMonth.value;
  backfillCalendarMonth.value = new Date(base.getFullYear(), base.getMonth() + delta, 1);
}
function toggleBackfillDate(ymd) {
  if (!ymd || ymd > todayYmd.value) return;
  const set = new Set(backfillSelectedDates.value);
  if (set.has(ymd)) set.delete(ymd);
  else set.add(ymd);
  backfillSelectedDates.value = [...set].sort();
}
function clearBackfillDates() {
  backfillSelectedDates.value = [];
}
function openBackfillCsvImporter() {
  if (!props.branchId) {
    alert('請先選擇分校，再匯入補登課程');
    return;
  }
  if (backfillCsvInputRef.value) {
    backfillCsvInputRef.value.click();
  }
}
function parseCsvLine(line) {
  const out = [];
  let cur = '';
  let inQuotes = false;
  for (let i = 0; i < line.length; i++) {
    const ch = line[i];
    if (ch === '"') {
      if (inQuotes && line[i + 1] === '"') {
        cur += '"';
        i++;
      } else {
        inQuotes = !inQuotes;
      }
      continue;
    }
    if (ch === ',' && !inQuotes) {
      out.push(cur);
      cur = '';
      continue;
    }
    cur += ch;
  }
  out.push(cur);
  return out;
}
function normalizeStudentName(name) {
  return String(name || '').replace(/\u3000/g, ' ').replace(/\s+/g, '').trim();
}
function normalizeTeacherName(name) {
  return normalizeStudentName(name).replace(/老師/g, '').replace(/teacher/ig, '');
}
function mapSubjectFromCsv(text) {
  const key = normalizeStudentName(text).toLowerCase();
  if (!key) return null;
  if (key.includes('數學') || key === 'math') return 'Math';
  if (key.includes('英文') || key === 'english') return 'English';
  if (key.includes('國文') || key.includes('中文') || key === 'chinese') return 'Chinese';
  if (key.includes('理化') || key.includes('自然') || key === 'science') return 'Science';
  if (key.includes('化學') || key === 'chemistry') return 'Chemistry';
  if (key.includes('物理') || key === 'physics') return 'Physics';
  if (key.includes('生物') || key === 'biology') return 'Biology';
  if (key.includes('社會') || key === 'social') return 'Social';
  return null;
}
function parseStudentCell(cell) {
  const raw = String(cell || '').replace(/\u3000/g, ' ').trim();
  if (!raw) return null;
  const typeMatch = raw.match(/1\s*對\s*([123])/);
  let classType = 'one_on_one';
  if (typeMatch?.[1] === '2') classType = 'one_on_two';
  else if (typeMatch?.[1] === '3') classType = 'one_on_three';

  let studentName = raw
    .replace(/1\s*對\s*[123]/g, '')
    .replace(/\d+(\.\d+)?\s*[Hh]/g, '')
    .replace(/[()（）]/g, ' ')
    .trim();
  studentName = normalizeStudentName(studentName);
  if (!studentName) return null;
  return { student_name: studentName, class_type: classType };
}
function parseBackfillCourseCsv(text) {
  const normalized = String(text || '').replace(/^\uFEFF/, '');
  const lines = normalized.split(/\r?\n/);
  const entries = [];
  for (const line of lines) {
    if (!line || !line.trim()) continue;
    const cols = parseCsvLine(line).map((c) => String(c || '').trim());
    const subjectRaw = cols[0] || '';
    const teacherRaw = cols[1] || '';
    if (!subjectRaw && !teacherRaw) continue;
    if (subjectRaw === '科目' || subjectRaw.includes('備註')) continue;
    const subject = mapSubjectFromCsv(subjectRaw);
    for (let i = 2; i < cols.length; i++) {
      const parsed = parseStudentCell(cols[i]);
      if (!parsed) continue;
      entries.push({
        subject,
        teacher_name: teacherRaw,
        student_name: parsed.student_name,
        class_type: parsed.class_type,
      });
    }
  }
  return entries;
}
async function importBackfillCoursesFromCsv(event) {
  const file = event?.target?.files?.[0];
  if (!file) return;
  if (!props.branchId) {
    alert('請先選擇分校，再匯入補登課程');
    event.target.value = '';
    return;
  }

  backfillImporting.value = true;
  try {
    await Promise.all([loadStudents(), loadTeachers()]);

    const text = await file.text();
    const parsedEntries = parseBackfillCourseCsv(text);
    if (!parsedEntries.length) {
      alert('檔案沒有可匯入的課程資料，請確認 CSV 格式');
      return;
    }

    const studentMap = new Map();
    (allStudents.value || []).forEach((s) => {
      studentMap.set(normalizeStudentName(s.name), s);
    });
    const teacherMap = new Map();
    (teachers.value || []).forEach((t) => {
      teacherMap.set(normalizeTeacherName(t.username), t);
    });

    const token = await getAccessToken();
    if (!token) {
      alert('請重新登入後再試');
      return;
    }

    const sessionsPurchased = Math.max(0, Number(backfillForm.value.sessions_purchased) || 0);
    if (sessionsPurchased <= 0) {
      alert('請先設定「已購買堂數」大於 0，再進行 CSV 匯入');
      return;
    }
    const selectedDays = (backfillForm.value.days_of_week || []).map(Number).filter((d) => d >= 1 && d <= 7);
    const startTime = normalizeTo30Min(backfillForm.value.start_time || '16:00');
    const durationHours = Number(backfillForm.value.duration_hours) || 2;
    const endTime = computeEndTime(startTime, durationHours);
    const selectedLegacyDates = [...new Set((backfillSelectedDates.value || []).filter(Boolean))].sort();
    const firstClassDate = selectedLegacyDates[0] || null;

    let created = 0;
    const skipped = [];
    const failed = [];

    const toImport = parsedEntries.slice(0, 500);
    for (const row of toImport) {
      if (!row.subject) {
        skipped.push(`科目無法辨識：${row.student_name}`);
        continue;
      }
      const student = studentMap.get(normalizeStudentName(row.student_name));
      if (!student) {
        skipped.push(`找不到學生：${row.student_name}`);
        continue;
      }
      const teacher = teacherMap.get(normalizeTeacherName(row.teacher_name));
      if (!teacher) {
        skipped.push(`找不到老師（分校內）：${row.teacher_name}`);
        continue;
      }

      const payload = {
        student_id: student.id,
        subject: row.subject,
        teacher_id: teacher.id,
        class_type: row.class_type || backfillForm.value.class_type || 'one_on_one',
        rate_per_30min: Number(backfillForm.value.rate_per_30min) || 500,
        duration_hours: durationHours,
        payment_type: 'session',
        sessions_purchased: sessionsPurchased,
        remaining_sessions: sessionsPurchased,
        settlement_day: null,
        monthly_sessions: null,
        first_class_date: firstClassDate,
        days_of_week: selectedDays,
        start_time: startTime,
        end_time: endTime,
        room_id: backfillForm.value.room_id || null,
        Memo: [backfillForm.value.memo, `CSV匯入:${file.name}`].filter(Boolean).join(' | '),
        skip_auto_sessions: true,
      };

      const res = await authedFetch('/api/v1/student-classes', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      }, token);
      if (res.ok) {
        created += 1;
      } else {
        const err = await res.json().catch(() => ({}));
        failed.push(`${row.student_name}/${row.teacher_name}: ${err?.message || '建立失敗'}`);
      }
    }

    const summary = [
      `CSV 匯入完成：${file.name}`,
      `成功建立課程：${created} 筆`,
      `略過：${skipped.length} 筆`,
      `失敗：${failed.length} 筆`,
    ];
    if (skipped.length) {
      summary.push('', `略過（前 10 筆）：`, ...skipped.slice(0, 10).map((x) => `- ${x}`));
    }
    if (failed.length) {
      summary.push('', `失敗（前 10 筆）：`, ...failed.slice(0, 10).map((x) => `- ${x}`));
    }
    alert(summary.join('\n'));
    await loadCourses();
  } catch (e) {
    alert('CSV 匯入補登失敗：' + (e?.message || '請稍後再試'));
  } finally {
    backfillImporting.value = false;
    if (event?.target) event.target.value = '';
  }
}

const showDuplicateInterceptModal = ref(false);
const duplicateConflicts = ref([]);
const interceptOriginalPayload = ref(null);
const interceptPendingClassType = ref('');
const forceSubmitting = ref(false);

async function onEnrollmentConflictDecision(decision) {
  const payload = interceptOriginalPayload.value;
  if (!payload) {
    showDuplicateInterceptModal.value = false;
    return;
  }
  forceSubmitting.value = true;
  try {
    const result = await createUniversalClassSchedule({
      ...payload,
      ...buildForceOverrideFields(decision),
    });
    showDuplicateInterceptModal.value = false;
    interceptOriginalPayload.value = null;
    const created = Number(result?.created_confirmed_sessions ?? 0) + Number(result?.created_future_sessions ?? 0);
    const label = decision?.force_reason === 'create_trial'
      ? '已建立試聽'
      : decision?.force_reason === 'renewal_next_term'
        ? '已建立下一期續報'
        : '已建立獨立課程';
    alert(`${label}（${created} 堂）`);
    // in-app #382: a forced manual course also starts with no lesson — open 排課 for it.
    if (payload.scheduling_policy === 'manual_occurrence' && result?.student_class_id) {
      pendingManualSessionId.value = Number(result.student_class_id);
      convertTrialStudentId.value = result.student_id ?? payload.student_id ?? null;
    }
    await loadCourses();
  } catch (err) {
    alert(err?.message || '建立失敗，請稍後再試');
  } finally {
    forceSubmitting.value = false;
  }
}

function interceptOpenManualSessionCM(conflict) {
  showDuplicateInterceptModal.value = false;
  const loaded = courses.value.find((c) => c.id === Number(conflict.existing_course_id));
  if (loaded) {
    openManualSessionModal(loaded);
    return;
  }
  pendingManualSessionId.value = Number(conflict.existing_course_id) || 0;
  convertTrialStudentId.value = interceptOriginalPayload.value?.student_id ?? null;
  loadCourses(1);
}
function interceptGoToPurchaseCM(conflict) {
  showDuplicateInterceptModal.value = false;
  const target = findCourseForPurchase(courses.value, conflict);
  if (target) {
    openCommercialPurchaseEntry(target);
    return;
  }
  alert('找不到要續課的課程，請重新整理後再從課程列點「續課」。');
}

async function handleUniversalBackfillSuccess(result) {
  showBackfillModal.value = false;
  // in-app #382: a manual course starts with no lesson — open 排課 for it right away.
  if (result?.scheduling_policy === 'manual_occurrence' && result.student_class_id) {
    pendingManualSessionId.value = Number(result.student_class_id);
    convertTrialStudentId.value = result.student_id ?? null;
  }
  await loadCourses();
  if (result?.package_id) {
    const memberCount = result?.members?.length ?? 0;
    const pkgName = result?.package?.name ?? '多科方案';
    showCreationBanner(memberCount > 0
      ? `方案「${pkgName}」已建立，共 ${memberCount} 個科目已加入課程管理列表`
      : `方案「${pkgName}」已建立，課程已加入課程管理列表`);
  } else if (result) {
    showCreationBanner('課程建立成功，已更新課程管理列表');
  }
}

function handleSchedulerDuplicateCM(evt) {
  showBackfillModal.value = false;
  duplicateConflicts.value = normalizeDuplicateConflicts(evt?.conflicts);
  interceptOriginalPayload.value = evt?.originalPayload || null;
  interceptPendingClassType.value = String(evt?.originalPayload?.class_type || '');
  showDuplicateInterceptModal.value = true;
}

// Edit
const showEditModal = ref(false);
let editDialogHandedOff = false;
const editScheduleOnly = ref(false);
const isLaravelCourse = (c) => Boolean(c && (c.data_source === 'laravel' || c.branch_name != null || c.room_name != null || c.settlement_day != null));
const canEditPaidFixedSchedule = (c) => isLaravelCourse(c) && isSessionMode(c) && !isManualOccurrenceCourse(c) && c.legacy_paid_flag_only !== true && c.payment_status === 'paid' && hasUniformFixedSlotDuration(c);
const editingId = ref(null);
const editingCourseFromLaravel = ref(false);
const editingCourseRaw = ref(null);
const editFormRef = ref(null);
const editForm = ref({});
const editFormSnapshot = ref('');
const editFormDirty = computed(() => Boolean(editFormSnapshot.value && JSON.stringify(editForm.value) !== editFormSnapshot.value));
const editSaveError = ref(null);
const showCourseTransfer = ref(false);
const courseTransferPrefill = ref(null);
// The one way to open 轉課 (CourseTransferModal): ⋯ menu, a refused 課程設定 save
// (in-app #409, prefilled) and any later deep link. Always resets the prefill.
function openCourseTransfer(course, prefill = null) {
  if (course && Number(course.id) !== Number(editingId.value)) editCourse(course, { openModal: false });
  courseTransferPrefill.value = prefill;
  showCourseTransfer.value = true;
}
const onCourseTransferDone = async () => {
  showCourseTransfer.value = false;
  courseTransferPrefill.value = null;
  closeCourseManager();
  editSaveError.value = null;
  await loadCourses();
  toastRef.value?.show?.({ title: '轉課完成', description: '轉課日之前的堂次留在舊合約，之後的堂次已轉到新合約。', variant: 'success', durationMs: 4000 });
};
// In-app #412: 轉給手足. The backend (SiblingContractTransferService) is the authority; this only hides the item
// where it can never apply (not a director, not a plain open session contract, not paid).
const siblingTransferCourse = ref(null);
// History must remain reachable even when a transfer has exhausted/closed the original course.
const subjectCreditCourse = ref(null);
const canSubjectCredit = c => ['director', 'super_admin'].includes(props.userRole) && isSessionMode(c);
const openSubjectCredit = c => { subjectCreditCourse.value = c; };
const canSiblingTransfer = (c) => ['director', 'super_admin'].includes(props.userRole)
  && isSessionMode(c) && !isPackageMember(c) && !effectiveClosedReason(c)
  && c.payment_status === 'paid';
const openSiblingTransfer = (c) => { siblingTransferCourse.value = c; };
const onSiblingTransferDone = async () => {
  siblingTransferCourse.value = null;
  closeCourseManager();
  await loadCourses();
  toastRef.value?.show?.({ title: '已轉給手足', description: '剩餘堂數與對應金額已轉到手足名下的新合約，請到他的課程排課。', variant: 'success', durationMs: 4000 });
};
const editability = ref(null);
const editabilityLoading = ref(false);
const editabilityError = ref('');
let editabilityRequestId = 0;
const showPackageConversionPreview = ref(false);
const packageConversionPreview = ref(null);
const packageConversionPreviewCourse = ref(null);
const packageConversionPreviewLoading = ref(false);
const packageConversionPreviewError = ref('');
let packageConversionPreviewRequestId = 0;
const editPackageInfo = computed(() => {
  const c = editingCourseRaw.value;
  if (!c?.PackageID) return null;
  return {
    id: c.PackageID,
    name: c.package_name || '共用方案',
    total_sessions: c.package_total_sessions ?? 0,
    remaining_sessions: c.package_remaining_sessions ?? 0,
    future_planned_sessions: c.package_future_planned_sessions ?? 0,
    overage_sessions: c.package_overage_sessions ?? 0,
    renewal_warning: !!c.package_renewal_warning,
    renewal_message: c.package_renewal_message || null,
  };
});
const editContextTitle = computed(() => {
  const c = editingCourseRaw.value;
  if (!c) return '';
  const subjectLabel = c.subject_name || c.subject || '';
  const studentName = c.student_name || '';
  return studentName ? `正在編輯：${subjectLabel} ／ ${studentName}` : `正在編輯：${subjectLabel}`;
});
const { partnerCampuses, currentBranchName, loadPartnerCampuses } = usePartnerCampuses(() => props.branchId);
const editabilityAffectedFields = computed(() => (
  (editability.value?.locked_fields || []).map(editabilityFieldLabel).filter(Boolean)
));

const EDITABILITY_ACTION_HANDLERS = new Set([
  'billing_correction',
  'transfer_sessions',
  'void_payment',
  'payment_report',
  'package_adjustment',
  'reconcile_usage',
  'new_contract',
  'course_transfer',
]);

function canOpenEditabilityAction(action) {
  return EDITABILITY_ACTION_HANDLERS.has(action);
}

const navigateToStudentCourse = (course) => {
  const studentId = Number(course?.student_id ?? course?.StudentID ?? 0);
  const courseId = Number(course?.id ?? 0);
  emit('navigate', {
    target: 'students',
    studentId: Number.isSafeInteger(studentId) && studentId > 0 ? studentId : null,
    courseId: Number.isSafeInteger(courseId) && courseId > 0 ? courseId : null,
    intent: 'edit',
  });
};

async function openEditabilityAction(action) {
  const course = editingCourseRaw.value;
  if (!course) return;
  // 轉課 carries the refused edits over (in-app #409), so nothing is discarded.
  if (action === 'course_transfer') {
    openCourseTransfer(course, editSaveError.value?.transferPrefill || null);
    return;
  }
  if (editFormSnapshot.value && JSON.stringify(editForm.value) !== editFormSnapshot.value) {
    if (!await askConfirm({ title: '捨棄尚未儲存的修改？', message: '前往帳務更正會捨棄你目前在編輯畫面改的內容。', confirmLabel: '捨棄並前往', danger: true })) return;
  }
  editDialogHandedOff = true;
  showEditModal.value = false;
  if (action === 'billing_correction') {
    openBillingCorrectionModal(course);
  } else if (action === 'transfer_sessions') {
    openTransferSessionsModal(course);
  } else if (action === 'void_payment' || action === 'payment_report') {
    goToTuitionBilling(course);
  } else if (action === 'package_adjustment') {
    openPackageAdjustmentModal(course);
  } else if (action === 'reconcile_usage') {
    emit('navigate', 'duplicate-review');
  } else if (action === 'new_contract') {
    emit('navigate', buildStudentsCommercialNav(course, { intent: 'create' }));
  }
}

async function loadCourseEditability(courseId) {
  const requestId = ++editabilityRequestId;
  editabilityLoading.value = true;
  editabilityError.value = '';
  try {
    const token = await getAccessToken();
    if (!token) throw new Error('登入狀態已失效，無法完成預檢。');
    const res = await authedFetch(`/api/v1/student-classes/${courseId}/editability`, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    }, token);
    const body = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(body?.message || `預檢失敗（${res.status}）`);
    if (requestId === editabilityRequestId) editability.value = body;
  } catch (error) {
    if (requestId === editabilityRequestId) {
      editability.value = null;
      editabilityError.value = error?.message || '課程狀態預檢失敗。';
    }
  } finally {
    if (requestId === editabilityRequestId) editabilityLoading.value = false;
  }
}

async function openPackageConversionPreview(course) {
  const courseId = Number(course?.id ?? course?.ID ?? 0);
  if (!Number.isSafeInteger(courseId) || courseId <= 0) return;
  const requestId = ++packageConversionPreviewRequestId;
  packageConversionPreviewCourse.value = course;
  packageConversionPreview.value = null;
  packageConversionPreviewError.value = '';
  packageConversionPreviewLoading.value = true;
  showPackageConversionPreview.value = true;
  try {
    const result = await previewSingleCoursePackageConversion(courseId);
    if (requestId === packageConversionPreviewRequestId) packageConversionPreview.value = result;
  } catch (error) {
    if (requestId === packageConversionPreviewRequestId) {
      packageConversionPreviewError.value = error?.message || '無法完成轉換預檢。';
    }
  } finally {
    if (requestId === packageConversionPreviewRequestId) packageConversionPreviewLoading.value = false;
  }
}

function closePackageConversionPreview() {
  if (packageConversionPreviewLoading.value) return;
  packageConversionPreviewRequestId += 1;
  showPackageConversionPreview.value = false;
  packageConversionPreview.value = null;
  packageConversionPreviewCourse.value = null;
  packageConversionPreviewError.value = '';
}

function retryPackageConversionPreview() {
  if (packageConversionPreviewCourse.value) {
    void openPackageConversionPreview(packageConversionPreviewCourse.value);
  }
}

function goToNewPackageFromPreview() {
  const studentId = Number(packageConversionPreviewCourse.value?.student_id
    ?? packageConversionPreviewCourse.value?.StudentID
    ?? packageConversionPreview.value?.student_class?.student_id
    ?? 0);
  closePackageConversionPreview();
  emit('navigate', {
    target: 'students',
    studentId: Number.isSafeInteger(studentId) && studentId > 0 ? studentId : null,
    intent: 'new_package',
  });
}

function continuePackageConversionFromPreview() {
  const course = packageConversionPreviewCourse.value;
  closePackageConversionPreview();
  if (course) openPackageConversion(course);
}
/** 開啟編輯時的排課指紋；變更時由同一次更新交易同步未上堂次 */
const editScheduleBaseline = ref(null);
const originalFirstClassDate = ref('');
const rooms = ref([]);
const settlementDayOptions = Array.from({ length: 31 }, (_, i) => i + 1);
const showPurchaseModal = ref(false);
const purchaseCourse = ref(null);
const historyCourse = ref(null);
const { history: packageHistory, reload: reloadHistory, submit: changePackage } = usePackageSessionChange(
  () => historyCourse.value || (showPurchaseModal.value ? purchaseCourse.value : null), () => props.branchId, () => props.userRole);
watch([() => props.branchId, () => props.userRole], () => { historyCourse.value = null; }, { flush: 'sync' });
const purchaseSubmitting = ref(false);
const purchaseError = ref('');
const purchaseAsSheet = ref(false); // true only for the row 續課 entry; trial/package-set keep the centered modal
const showRenewMonthlyModal = ref(false);
const renewMonthlyCourse = ref(null);
const renewMonthlyForm = ref({});
const renewMonthlySubmitting = ref(false);
const renewMonthlyWarnings = ref([]);
const renewMonthlyPreviewRequestId = ref(0);


const showBillingCorrectionModal = ref(false);
const {
  showModal: showContractAmendmentModal, course: contractAmendmentCourse, preview: contractAmendmentPreview,
  previewLoading: contractAmendmentPreviewLoading, submitting: contractAmendmentSubmitting, error: contractAmendmentError,
  open: openContractAmendmentModal, close: closeContractAmendmentModal,
  loadPreview: previewContractAmendment, submit: submitContractAmendment,
  showRevertModal: showContractRevertModal, revertCourse: contractRevertCourse, revertPreview: contractRevertPreview,
  revertLoading: contractRevertLoading, revertSubmitting: contractRevertSubmitting, revertError: contractRevertError,
  openRevert: openContractRevertModal, submitRevert: submitContractRevert,
} = useContractAmendment({
  reload: () => loadCourses(),
  notify: (opts) => toastRef.value?.show?.(opts),
});
const showContractAdjustmentModal = ref(false);
const contractAdjustmentCourse = ref(null);
const billingCorrectionCourse = ref(null);
const billingCorrectionSubmitting = ref(false);
const billingCorrectionForm = ref({ new_session_count: 1, new_charge: 0, reason: '' });
const billingCorrectionBlocked = ref(null);
const billingCorrectionPreview = ref(null);
const correctionSummary = ref(null);
const correctionAdds = computed(() => !!billingCorrectionPreview.value?.schedule_plan?.sessions?.length);
const correctionDates = computed(() => correctionAdds.value
  ? billingCorrectionPreview.value.schedule_plan.sessions
  : billingCorrectionPreview.value?.affected_scheduled_sessions ?? []);
const correctionAction = computed(() => {
  if (!billingCorrectionPreview.value) return '預覽更正內容';
  if (correctionAdds.value) return '確認更正並排課';
  return correctionDates.value.length ? '確認並取消超額預排' : '確認更正';
});
const correctionEffect = computed(() => {
  const count = correctionDates.value.length;
  const plan = billingCorrectionPreview.value?.schedule_plan;
  if (count && !correctionAdds.value) return `會取消最後 ${count} 堂預排，已上課紀錄不變。`;
  if (!plan) return '';
  return [
    count && `會多排 ${count} 堂`,
    plan.covered && `${plan.covered} 堂已上或已排`,
    plan.unplanned && `${plan.reason === 'conflict' ? '時段衝突，' : ''}${plan.unplanned} 堂待排`,
  ].filter(Boolean).join('，');
});
const billingCorrectionExpectedCharge = computed(() => {
  const course = billingCorrectionCourse.value;
  const count = Number(billingCorrectionForm.value.new_session_count || 0);
  const rate = Number(course?.rate_per_30min ?? course?.Rate ?? course?.rate ?? 0);
  return Math.round(rate * count);
});

watch(() => billingCorrectionForm.value.new_session_count, count => {
  if (Number.isInteger(count) && count > 0 && billingCorrectionExpectedCharge.value > 0) {
    billingCorrectionForm.value.new_charge = billingCorrectionExpectedCharge.value;
  }
});
watch(billingCorrectionForm, () => {
  billingCorrectionPreview.value = null;
  billingCorrectionBlocked.value = null;
}, { deep: true });

function openBillingCorrectionModal(course) {
  const count = Number(course?.sessions_purchased ?? course?.SessionCount ?? 0);
  const rate = Number(course?.rate_per_30min ?? course?.Rate ?? course?.rate ?? 0);
  billingCorrectionCourse.value = course;
  billingCorrectionForm.value = {
    new_session_count: count,
    new_charge: Math.round(rate * count),
    reason: '',
  };
  billingCorrectionBlocked.value = null;
  billingCorrectionPreview.value = null;
  billingCorrectionSnapshot = JSON.stringify(billingCorrectionForm.value);
  showBillingCorrectionModal.value = true;
}
// Esc and 取消 ask first when a field changed since the dialog opened; an outside click does not close it. Nothing closes while it submits.
let billingCorrectionSnapshot = '';
const { requestClose: requestCloseBillingCorrection } = useEditDialogCloseGuard({
  isOpen: () => showBillingCorrectionModal.value && !billingCorrectionSubmitting.value,
  isDirty: () => JSON.stringify(billingCorrectionForm.value) !== billingCorrectionSnapshot,
  ask: () => askDiscardChanges('更正的內容有修改，還沒送出。'),
  close: () => { showBillingCorrectionModal.value = false; },
});

function openBillingCorrectionCalendar() {
  const course = billingCorrectionCourse.value;
  const date = billingCorrectionBlocked.value?.firstAffectedDate;
  if (!course || !date) return;
  showBillingCorrectionModal.value = false;
  emit('navigate', {
    target: 'calendar',
    studentId: course.student_id ?? course.StudentID ?? null,
    courseId: course.id ?? course.ID ?? null,
    date,
  });
}

function isBillingCorrectionStructureEligible(course) {
  return Boolean(course)
    && isSessionMode(course)
    && !isPackageMember(course)
    && !isTutoringCourse(course)
    && !isTutoringBillingAnomaly(course);
}

function isUnpaidCountCourse(course) {
  return isBillingCorrectionStructureEligible(course) && course?.payment_status === 'unpaid';
}

function openContractAdjustmentModal(course) {
  contractAdjustmentCourse.value = course;
  if (!isSessionMode(course) || isPackageMember(course)) {
    openTransferSessionsModal(course);
    return;
  }
  showContractAdjustmentModal.value = true;
}

function chooseContractAdjustment(action) {
  const course = contractAdjustmentCourse.value;
  showContractAdjustmentModal.value = false;
  if (!course) return;
  if (action === 'schedule') {
    if (courseManagerEnabled) {
      openCourseManager(course, 'sessions');
      nextTick(() => document.getElementById('cm-tab-sessions')?.focus());
    } else runRowAction(course, 'reschedule');
    return;
  }
  if (action === 'schedule-settings') {
    if (!canEditPaidFixedSchedule(course)) return;
    if (courseManagerEnabled) openCourseManager(course, 'settings', { scheduleOnly: true });
    else editCourse(course, { scheduleOnly: true });
    return;
  }
  // #4014 (Founder Q8=A): adding lessons = the course row's existing 續課／加購 entry.
  if (action === 'renew') { openCommercialPurchaseEntry(course); return; }
  if (action === 'billing') {
    if (!isUnpaidCountCourse(course)) return;
    openBillingCorrectionModal(course);
    return;
  }
  if (action === 'sibling-transfer') { if (canSiblingTransfer(course)) openSiblingTransfer(course); return; }
  if (action === 'transfer') openTransferSessionsModal(course);
  if (action === 'amendment') openContractAmendmentModal(course);
}

async function submitBillingCorrection() {
  const course = billingCorrectionCourse.value;
  if (!course || billingCorrectionSubmitting.value) return;
  const branchId = props.branchId;
  const count = Number(billingCorrectionForm.value.new_session_count || 0);
  const charge = Number(billingCorrectionForm.value.new_charge || 0);
  const reason = String(billingCorrectionForm.value.reason || '').trim();
  if (!Number.isInteger(count) || count < 1 || !Number.isInteger(charge) || charge < 0 || !reason) {
    toastRef.value?.show?.({ title: '資料不完整', description: '請填寫有效堂數、金額與更正原因。', variant: 'error', durationMs: 4000 });
    return;
  }
  billingCorrectionBlocked.value = null;
  billingCorrectionSubmitting.value = true;
  try {
    const token = await getAccessToken();
    if (!token) throw new Error('登入狀態已失效，請重新登入。');
    const res = await authedFetch(`/api/v1/student-classes/${course.id}/billing-correction`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        new_session_count: count,
        new_charge: charge,
        reason,
        ...(count > Number(course.sessions_purchased ?? course.SessionCount) ? { with_schedule: true } : {}),
        ...(billingCorrectionPreview.value
          ? { confirmation_token: billingCorrectionPreview.value.confirmation_token }
          : { preview: true }),
      }),
    }, token);
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
      // Keep this on-screen (not just a toast that vanishes) — the person acting on
      // it needs to see *why* it's blocked and what to do instead, not just retry.
      const blocked = buildBillingCorrectionBlockedState(body);
      if (blocked.resetsPreview) {
        billingCorrectionPreview.value = null;
      }
      billingCorrectionBlocked.value = blocked;
      return;
    }
    if (body?.requires_confirmation) {
      billingCorrectionPreview.value = body;
      await nextTick();
      correctionSummary.value?.focus();
      return;
    }
    const addedLessons = body?.student_class_id === Number(course.id)
      && Number.isInteger(body.old_session_count) && body.new_session_count > body.old_session_count
      && body.remaining_sessions > 0;
    showBillingCorrectionModal.value = false;
    billingCorrectionPreview.value = null;
    const refreshed = await loadCourses(addedLessons ? pagination.value.page : 1).catch(() => null);
    const successNotice = {
      title: '未收款堂數已更正',
      description: `已更新為 ${body?.new_session_count ?? count} 堂／$${Number(body?.new_charge ?? charge).toLocaleString()}，已上課紀錄維持不變。`,
    };
    const canOfferScheduling = addedLessons && (!body.schedule_plan || body.schedule_plan.unplanned > 0)
      && refreshed?.ok && pageVisible && props.branchId === branchId
      && !showBillingCorrectionModal.value && !showQuickAddSessionModal.value
      && courseListSource === 'primary' && !sessionDataLoadFailed.value;
    const updatedCourse = canOfferScheduling ? courses.value.find(row => row.id === body.student_class_id) : null;
    const updatedCount = Number(updatedCourse?.sessions_purchased ?? updatedCourse?.SessionCount);
    if (!updatedCourse || updatedCount !== body.new_session_count || !canQuickAddSession(updatedCourse)
      || !['quick_add', 'arrange_makeup'].includes(planningStatusFor(updatedCourse)?.action)) {
      toastRef.value?.show?.({ ...successNotice, variant: 'success', durationMs: 5000 });
      return;
    }
    openQuickAddSessionModal(updatedCourse);
    quickAddBillingNotice.value = successNotice;
    await nextTick();
    quickAddSessionModal.value?.focusTitle();
  } catch (error) {
    billingCorrectionBlocked.value = buildBillingCorrectionBlockedState({ message: error?.message || '請稍後再試。' });
  } finally {
    billingCorrectionSubmitting.value = false;
  }
}

function focusAfterBillingCorrection(event) {
  if (!showQuickAddSessionModal.value) {
    returnFocusToCourseRow(event, billingCorrectionCourse.value);
    return;
  }
  focusQuickAddOnHandoff(event);
}

function focusQuickAddOnHandoff(event) {
  if (!showQuickAddSessionModal.value) return;
  event.preventDefault();
  requestAnimationFrame(() => quickAddSessionModal.value?.focusTitle());
}

function returnFocusAfterQuickAdd(event) {
  if (courseManagerOpen.value) {
    event.preventDefault();
    document.getElementById('cm-title')?.focus();
  } else if (!showEditModal.value) {
    returnFocusToCourseRow(event, quickAddSessionCourse.value);
  }
}

const {
  showModal: showTransferSessionsModal, course: transferSessionsCourse, submitting: transferSessionsSubmitting,
  error: transferSessionsError, nextActions: transferSessionsNextActions, targetCourses: transferTargetCourses,
  targetCoursesLoading: transferTargetCoursesLoading, sessionOptions: transferSessionsSessionOptions,
  open: openTransferSessionsModal, openBillingNextStep: openTransferBillingNextStep,
  openTargetPurchase: openTransferTargetPurchase, submit: submitTransferSessions,
} = useTransferSessions({
  allSessionUnits,
  goToBilling: (course) => goToTuitionBilling(course),
  goToPurchase: (course) => openCommercialPurchaseEntry(course),
  reload: () => loadCourses(),
  notify: (opts) => toastRef.value?.show?.(opts),
});
const purchaseForm = ref({
  sessions: 8,
  start_date: '',
  student_name: '',
  subject: 'Math',
});
watch(purchaseForm, () => { purchaseError.value = ''; }, { deep: true });
const beginRenewalReview = useScopedConfirm(() => [props.branchId, props.userRole, showPurchaseModal.value, purchaseCourse.value?.id, purchaseForm.value]);
const showQuickAddSessionModal = ref(false);
const quickAddBillingNotice = ref(null);
const quickAddSessionModal = ref(null);
const quickAddSessionCourse = ref(null);
const quickAddConflict = ref(null);
const quickAddChecking = ref(false);
const quickAddSaving = ref(false);
let quickAddCheckVersion = 0;
let quickAddCheckController = null;
const quickAddSessionForm = ref({
  session_date: '',
  start_time: '16:00',
  duration_minutes: 120,
  note: '',
  auto_approve: false,
  student_name: '',
  subject: 'Math',
});
const showManualSessionModal = ref(false);
const {
  show: monthlyCorrectionShow, candidates: monthlyCorrectionCandidates, form: monthlyCorrectionForm, preview: monthlyCorrectionPreview,
  blocked: monthlyCorrectionBlocked, loading: monthlyCorrectionLoading, error: monthlyCorrectionError, open: openMonthlyCorrection,
  close: closeMonthlyCorrection, check: checkMonthlyCorrection, invalidate: invalidateMonthlyCorrection,
} = useMonthlyCorrectionPreview();
const pendingMonthlyBooking = ref(null);
const manualSessionCourse = ref(null);
const manualSessionCheck = ref(null);
const manualSessionChecking = ref(false);
const manualSessionSubmitting = ref(false);
const manualSessionForm = ref({ session_date: '', start_time: '16:00' });
// 每次檢查都帶版本，避免較早發出的 422 覆蓋主任剛選好的有效日期結果。
let manualSessionCheckVersion = 0;
let manualSessionCheckController = null;
const { links: manualPackageLinks, state: packageLookup, open: reviewSharedCourse } = useSharedBookingReview({
  scope() {
    if (!showManualSessionModal.value || !packageBookingAdvice(manualSessionCheck.value)?.review
      || !pageVisible || !isDirectorRole(props.userRole) || isMonthlyMode(manualSessionCourse.value)
      || manualSessionChecking.value || manualSessionSubmitting.value || coursesLoading.value
      || listRefreshFailed.value || !props.branchId || courseListSource !== 'primary'
      || courseListBranchId !== props.branchId) return null;
    return { source: manualSessionCourse.value, courses: courses.value, branchId: props.branchId };
  },
  sessionRows: () => sessionDataLoadFailed.value ? {} : classSessionsByCourse.value,
  today: () => todayYmd.value, getToken: getAccessToken, request: authedFetch,
  navigation: {
    managerOpen: () => courseManagerOpen.value, narrowed: handoffNarrowedList,
    deferRestore: () => { restoreAfterSharedReview = true; },
    close: closeManualSessionModal, openList: openUsageReviewSessions,
    openManager: course => openCourseManager(course, 'sessions'),
  },
});

const showPackageConversionModal = ref(false);
const packageConversionCourse = ref(null);
const packageConversionSubmitting = ref(false);
const packageConversionForm = ref({ name: '', subject_name: '', teacher_id: '' });
const packageConversionSubjects = computed(() => {
  const source = String(packageConversionCourse.value?.subject_name || packageConversionCourse.value?.subject || '').trim();
  return (subjectOptions.value || []).filter((subject) => String(subject?.label || subject?.value || '').trim() !== source);
});
const courseIdForAction = (course) => Number(course?.id ?? course?.ID ?? 0);
const isManualOccurrenceCourse = (course) => String(course?.scheduling_policy || 'auto_recurrence') === 'manual_occurrence';
const {
  target: pauseConfirmTarget, submitting: pauseConfirmSubmitting, cancelRemaining: pauseCancelRemaining, reopenReason: pauseReopenReason,
  isResume: pauseConfirmIsResume, impacts: pauseConfirmImpacts,
  request: requestCoursePause, confirm: confirmCoursePause,
} = useCoursePause({
  courseLock: courseCloseFlow,
  onChanged: async () => {
    await loadCourses();
    syncCourseManagerCourseFromList();
  },
});

const courseSessionCalendarEnabled = isCourseSessionCalendarEnabled(perfFlags);
const courseSessionCalendarOpen = ref(new Set());
const courseManagerEnabled = perfFlags.COURSE_MANAGER_V1 === true;
const courseManagerOpen = ref(false);
const courseManagerCourse = ref(null);
const courseManagerTab = ref('overview');
const courseManagerSessionFocusId = ref(null);
const sessionFocusLoad = ref(null);
const {
  editTeachingCampusOptions,
  editRoomOptions,
  editTeacherOptions,
  partnerEditLoading,
} = useTeachingCampusEditPickers({
  getBranchId: () => props.branchId,
  form: editForm,
  isOpen: () => showEditModal.value || courseManagerOpen.value,
  editingId,
  editingCourseRaw,
  partnerCampuses,
  currentBranchName,
  baseTeachers: teachers,
  baseRooms: rooms,
});
function courseManagerStatusLabel(c) {
  if (!c) return '';
  if (c.status === 'inactive' && !effectiveClosedReason(c)) return '暫停';
  const closed = effectiveClosedReason(c);
  if (isClosedReason(closed)) {
    return closed === 'contract_amended' ? '合約已提前結束' : '已結案';
  }
  return '進行中';
}
function courseManagerScheduleSummary(c) {
  const lines = formatDayTimeSlotLines(c);
  if (lines.length) return lines.join('、');
  if ((c.days_of_week || []).length) return `${(c.days_of_week || []).map((d) => dayLabel(d)).join('、')} ${c.start_time || ''}~${c.end_time || ''}`.trim();
  if (c.day_of_week) return `${dayLabel(c.day_of_week)} ${c.start_time || ''}~${c.end_time || ''}`.trim();
  return '';
}
function courseManagerRemainingLabel(c) {
  if (isMonthlySummaryCourse(c)) return monthlyLessonLabel(c, true);
  if (!isSessionMode(c)) return `已上 ${getCompletedSessionCount(c)} 堂`;
  const rem = displayRemainingSessions(c);
  const purchased = c.sessions_purchased ?? c.SessionsPurchased;
  return purchased != null ? `剩餘 ${rem ?? '—'} / ${purchased} 堂` : `剩餘 ${rem ?? '—'} 堂`;
}
function courseManagerNextSessionLabel(c) {
  const today = ymdInTaipei();
  const next = (primarySessionUnits(c) || []).find((u) => String(u.date || '').slice(0, 10) >= today);
  return next ? formatSessionChipDate(next) : '';
}
function courseManagerOverviewNeeds(c) {
  const needs = [];
  if (isSessionMode(c) && isLowRemaining(Number(displayRemainingSessions(c) ?? 99))) {
    needs.push({ id: 'low-sessions', title: `剩餘 ${displayRemainingSessions(c)} 堂`, detail: '建議續課', action: 'purchase', actionLabel: purchaseActionLabel(c) });
  }
  const makeups = pendingMakeupsByCourse.value?.[c.id] ?? [];
  if (makeups.length) needs.push({ id: 'makeup', title: `${makeups.length} 堂待補課`, action: 'quick-add', actionLabel: '安排補課' });
  if (c.usage_balance_status === 'review_required') needs.push({ id: 'usage-review', title: '堂數待對帳', action: 'review-usage-sessions', actionLabel: '查看上課紀錄' });
  return needs;
}
async function openCourseManager(c, tab = 'overview', options = {}) {
  closeActionMenu();
  courseManagerCourse.value = c;
  courseManagerTab.value = tab;
  courseManagerSessionFocusId.value = options.sessionId ?? null;
  sessionFocusLoad.value = null;
  courseManagerOpen.value = true;
  const expanded = expandedDates.value.has(c.id);
  // List refreshes replace the cache but keep expansion state, including off-list siblings.
  if (!expanded || !Array.isArray(classSessionsByCourse.value[c.id])) {
    const pendingDates = expanded ? ensureCompletedSessionDatesLoaded(c) : toggleDatesAndMakeups(c);
    if (courseManagerSessionFocusId.value && pendingDates) {
      sessionFocusLoad.value = pendingDates;
      await pendingDates;
      if (sessionFocusLoad.value === pendingDates) sessionFocusLoad.value = null;
    }
  }
  if (tab === 'settings') {
    await nextTick();
    editCourse(c, { ...options, openModal: false });
  }
}

async function openUsageReviewSessions(course) {
  if (courseManagerEnabled && !isCourseManagementHistory(course)) {
    await openCourseManager(course, 'sessions');
    return;
  }
  if (!expandedDates.value.has(course.id)) toggleDatesAndMakeups(course);
  await nextTick();
  document.getElementById(`course-usage-session-heading-${course.id}`)?.focus();
}

function closeCourseManager() {
  courseManagerOpen.value = false;
  editScheduleOnly.value = false;
  courseManagerCourse.value = null;
  courseManagerTab.value = 'overview';
  courseManagerSessionFocusId.value = null;
  sessionFocusLoad.value = null;
  showEditModal.value = false;
  if (restoreAfterSharedReview) loadCourses(1);
}
// The one 放棄未儲存的變更？ question every form dialog on this page asks (編輯課程, 更正未收款堂數, 轉成多科共用).
const askDiscardChanges = (message) => askConfirm({ title: '放棄未儲存的變更？', message, confirmLabel: '放棄變更', danger: true });
// A dialog opened from a row's 更多 menu hands focus back to that menu button when it closes (the menu item that opened it is gone by then).
function returnFocusToCourseRow(event, course) {
  const id = course?.id ?? course?.ID;
  const trigger = id != null ? document.querySelector(`[data-contract-id="${id}"] .action-menu-trigger`) : null;
  if (!trigger) return;
  event.preventDefault();
  trigger.focus();
}

function returnFocusAfterCourseEdit(event) {
  if (editDialogHandedOff) {
    event.preventDefault();
  } else if (!showEditModal.value) {
    returnFocusToCourseRow(event, editingCourseRaw.value);
  }
}

// 編輯課程視窗: Esc and 取消 share this guard; unsaved edits ask first (same wording as leaveCourseManagerSettings).
const { requestClose: requestCloseEditDialog } = useEditDialogCloseGuard({
  isOpen: () => showEditModal.value && !courseEditSaving.value,
  isDirty: () => editFormDirty.value,
  ask: () => askDiscardChanges('課程設定有修改還沒儲存。'),
  close: () => { showEditModal.value = false; },
});
async function requestCloseCourseManager() {
  if (courseEditSaving.value) return;
  if (courseManagerTab.value === 'settings' && !(await leaveCourseManagerSettings())) return;
  closeCourseManager();
}
async function leaveCourseManagerSettings() {
  if (courseEditSaving.value) return false;
  const dirty = editFormSnapshot.value && JSON.stringify(editForm.value) !== editFormSnapshot.value;
  if (dirty && !await askDiscardChanges('課程設定有修改還沒儲存。')) return false;
  if (dirty && editFormSnapshot.value) {
    try {
      editForm.value = JSON.parse(editFormSnapshot.value);
      editSaveError.value = null;
      if (courseManagerCourse.value) {
        editScheduleBaseline.value = scheduleFingerprintForEdit(editForm.value);
      }
    } catch (_) { /* keep current form if snapshot corrupt */ }
  }
  courseManagerTab.value = 'overview';
  return true;
}
// #4178: a drawer close that removed its own opener (course closed under 「進行中」) lands on the student's group, else the list.
const courseTableCard = ref(null);
const pauseCancelBtn = ref(null);
const deleteCancelBtn = ref(null);
function focusCourseListAfterDrawerClose(course) {
  const sid = course?.student_id ?? course?.StudentID;
  const toggle = sid != null && sid !== '' ? document.getElementById(studentGroupToggleId(`sid:${sid}`)) : null;
  (toggle || courseTableCard.value)?.focus();
}
function syncCourseManagerCourseFromList() {
  if (!courseManagerOpen.value || !courseManagerCourse.value) return;
  const next = (courses.value || []).find((x) => Number(x.id) === Number(courseManagerCourse.value.id));
  if (!next) { closeCourseManager(); return; }
  courseManagerCourse.value = next;
}
function reportCurrentCourse(trigger) {
  const row = courseManagerCourse.value;
  if (!pageVisible || !courseManagerEnabled || !courseManagerOpen.value || !row
    || ledgerOpen.value || courseEditSaving.value || !isDirectorRole(props.userRole)) return;
  const verified = courseListSource === 'primary' && courseListBranchId === props.branchId
    && !coursesLoading.value && !listRefreshFailed.value && courseReportIds;
  const relatedReference = verified
    ? courseReportReference(window.location.origin, props.branchId, row, courses.value, courseReportIds.get(row))
    : null;
  trigger?.focus({ preventScroll: true });
  window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', {
    detail: { source: 'course-manager', relatedReference },
  }));
}
async function onCourseManagerTab(tab) {
  if (courseEditSaving.value || tab === courseManagerTab.value) return;
  if (courseManagerTab.value === 'settings' && !(await leaveCourseManagerSettings())) return;
  courseManagerTab.value = tab;
  const c = courseManagerCourse.value;
  // #4916: 設定 always opens the full editor; a finished 只改上課時間 (schedule-only) session does not stick.
  if (tab === 'settings' && c && (Number(editingId.value) !== Number(c.id) || editScheduleOnly.value)) editCourse(c, { openModal: false });
}
const courseManagerActionModel = (c) => {
  const m = rowModelFor(c, { fallback: 'manage', details: false });
  // The drawer is already "管理課程", so that entry (primary or displaced) never shows.
  const groups = m.groups.map((g) => ({ ...g, items: g.items.filter((i) => i.id !== 'manage') })).filter((g) => g.items.length);
  // in-app #29 (#4541): open this student's 學習日誌 from the drawer instead of switching pages and searching by hand.
  const end = groups.findIndex((g) => g.id === 'end');
  groups.splice(end < 0 ? groups.length : end, 0, { id: 'records', label: '紀錄', items: [{ id: 'learning-log', label: '學習日誌' }] });
  return { primary: m.primary.id === 'manage' ? null : m.primary, groups };
};
async function onCourseManagerMoveLesson({ mode, unit, date }) {
  const c = courseManagerCourse.value;
  if (!c) return;
  await moveLesson(c, mode, unit);
  // Calendar drag: prefill the existing 調課 form's new date; saving still needs its own confirm.
  if (date && sessionEditMode.value === 'reschedule') sessionEditForm.value.new_date = date;
}
function onCourseManagerOpenSession({ unit, date, id }) {
  const c = courseManagerCourse.value;
  if (c) openSessionEdit(c, date, id, unit);
}
function onCourseManagerAction({ name, payload } = {}) {
  const c = courseManagerCourse.value;
  if (!c || !name) return;
  const map = {
    pause: () => requestCoursePause(c), resume: () => requestCoursePause(c),
    // in-app #415: 結束課程 in the drawer closes in place (no jump to 學生管理).
    close: () => courseCloseFlow.closeFromDrawer(c), delete: () => { confirmDeleteTarget.value = c; },
    'monthly-correction': () => openMonthlyCorrection(c),
    'manual-session': () => openManualSessionModal(c),
    'quick-add': () => { if (canQuickAddSession(c) || isMonthlyMode(c)) openQuickAddSessionModal(c); },
    'retry-sessions': () => retryLoadCourseSessions(c),
    'cancel-makeup': () => { if (payload) cancelMakeupSchedule(payload, c); },
    invoice: () => openTuitionLedger(c), tuition: () => openTuitionLedger(c), ledger: () => openLedgerForCourse(c),
    'review-usage-sessions': async () => {
      await onCourseManagerTab('sessions');
      await nextTick();
      if (courseManagerTab.value === 'sessions') document.getElementById('cm-tab-sessions')?.focus();
    },
    purchase: () => openCommercialPurchaseEntry(c), 'contract-adjust': () => openContractAdjustmentModal(c),
    'package-preview': () => openPackageConversionPreview(c), 'payment-slip': () => openPaymentSlip(c),
    duplicate: () => duplicateCourseForTeacher(c),
    reschedule: () => runRowAction(c, 'reschedule'), substitute: () => runRowAction(c, 'substitute'),
    transfer: () => runRowAction(c, 'transfer'), 'contract-revert': () => openContractRevertModal(c),
    'sibling-transfer': () => openSiblingTransfer(c),
    'subject-credit': () => openSubjectCredit(c),
    'learning-log': () => emit('navigate', { target: 'learning', studentId: c.student_id ?? c.StudentID, studentName: c.student_name || '' }),
  };
  map[name]?.();
}

function toggleCourseSessionCalendar(courseId) {
  const next = new Set(courseSessionCalendarOpen.value);
  if (next.has(courseId)) next.delete(courseId);
  else next.add(courseId);
  courseSessionCalendarOpen.value = next;
}
function openCourseSessionCalendarCreate(course, payload = {}) {
  if (resolveCourseSessionCreateWriter(course) === 'none') return;
  const date = String(payload?.date || '').slice(0, 10);
  openManualSessionModal(course, date ? { date } : null);
}

const showCancelledSessions = ref(new Set());
function toggleCancelledSessions(courseId) {
  const next = new Set(showCancelledSessions.value);
  if (next.has(courseId)) next.delete(courseId);
  else next.add(courseId);
  showCancelledSessions.value = next;
}

const activeActionMenu = ref(null);
const actionMenuTriggers = new Map();
const actionMenus = new Map();

const setActionMenuTrigger = (courseId, element) => {
  if (element) actionMenuTriggers.set(courseId, element);
  else actionMenuTriggers.delete(courseId);
};

const setActionMenu = (courseId, element) => {
  if (element) actionMenus.set(courseId, element);
  else actionMenus.delete(courseId);
};

const actionMenuItems = (courseId) => Array.from(
  actionMenus.get(courseId)?.querySelectorAll('[role="menuitem"]:not(:disabled)') ?? [],
);

const focusActionMenuItem = (courseId, direction = 'first') => {
  const items = actionMenuItems(courseId);
  if (!items.length) return;
  if (direction === 'last') {
    items[items.length - 1]?.focus();
    return;
  }
  items[0]?.focus();
};

const toggleActionMenu = (courseId) => {
  activeActionMenu.value = activeActionMenu.value === courseId ? null : courseId;
};

const closeActionMenu = async ({ restoreFocus = false } = {}) => {
  const courseId = activeActionMenu.value;
  activeActionMenu.value = null;
  if (restoreFocus && courseId !== null) {
    await nextTick();
    actionMenuTriggers.get(courseId)?.focus();
  }
};

const handleActionMenuKeydown = async (courseId, event) => {
  const key = event.key;
  if (!['ArrowDown', 'ArrowUp', 'Home', 'End', 'Escape'].includes(key)) return;
  event.preventDefault();

  if (key === 'Escape') {
    await closeActionMenu({ restoreFocus: true });
    return;
  }

  if (activeActionMenu.value !== courseId) {
    activeActionMenu.value = courseId;
    await nextTick();
    focusActionMenuItem(courseId, key === 'ArrowUp' || key === 'End' ? 'last' : 'first');
    return;
  }

  const items = actionMenuItems(courseId);
  if (!items.length) return;
  if (key === 'Home') {
    items[0]?.focus();
    return;
  }
  if (key === 'End') {
    items[items.length - 1]?.focus();
    return;
  }
  const currentIndex = Math.max(0, items.indexOf(document.activeElement));
  const nextIndex = key === 'ArrowDown'
    ? (currentIndex + 1) % items.length
    : (currentIndex - 1 + items.length) % items.length;
  items[nextIndex]?.focus();
};

const localTodayYmd = () => {
  const d = new Date();
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
};

// Shown on the tag and as the reason a row of unknown status offers no close / 補課 action.
const UNKNOWN_CLASSIFICATION_HINT = '目前顯示的是備用資料，無法判斷課程狀態，請重新整理後再操作';

function canCloseCourse(c) {
  return !classificationUnknown(c)
    && !isPackageMember(c)
    && (isSessionMode(c) || isMonthlyMode(c))
    && !effectiveClosedReason(c);
}

// 新增課程: pick the student inside the same UniversalClassScheduler 學生管理 uses, then the same form.
function openCreateCourse() {
  schedulerInitialStudentId.value = '';
  schedulerInitialTeacherId.value = '';
  schedulerMode.value = 'create';
  showBackfillModal.value = true;
  loadRoomsForBranch();
}

async function duplicateCourseForTeacher(course) {
  const teacherName = course.teacher_name || '目前老師';
  const studentName = course.student_name || '學生';
  if (!await askConfirm({ title: `為${studentName}複製課程？`, message: dualTeacherCopyNotice(teacherName), confirmLabel: '開啟新增課程' })) return;
  backfillForm.value = {
    ...backfillForm.value,
    student_id: course.student_id || '',
    subject: course.subject || 'Math',
    teacher_id: '',
    class_type: course.class_type || 'one_on_one',
    rate_per_30min: course.rate_per_30min ?? 500,
    duration_hours: course.duration_hours ?? 2,
    payment_type: course.payment_type || 'session',
    sessions_purchased: course.sessions_purchased || 8,
    days_of_week: [],
    start_time: course.start_time || '16:00',
    room_id: course.room_id || null,
    memo: `雙師課程（同學生另一位老師，接續「${course.subject_name || course.subject || '原科目'}」）`,
  };
  const sid = Number(course.student_id ?? course.StudentID) || '';
  schedulerInitialStudentId.value = sid;
  schedulerInitialTeacherId.value = '';
  schedulerMode.value = 'backfill';
  showBackfillModal.value = true;
  loadRoomsForBranch();
}

// 月結課程的此入口其實是「結算／續約下月」（開 RenewMonthlyModal），
// 但舊標籤「加購堂數」對月結語意不通，主任找不到結算功能（in-app #141）。
function purchaseActionLabel(c) {
  if (c?.class_type === 'trial') return '轉為正式課程';
  if (!isSessionMode(c)) return '結算 / 續約下月';
  // in-app #429: one name for the count-mode extension, low remaining or not (Founder Q8=A).
  return RENEW_LESSONS_LABEL;
}
function purchaseActionIsRenew(c) {
  if (!isSessionMode(c)) return true;
  return isLowRemaining(displayRemainingSessions(c));
}
function purchaseActionTitle(c) {
  if (c?.class_type === 'trial') return '保留試聽紀錄並建立正式堂數課程';
  return isSessionMode(c) ? '續課（加買堂數）' : '月結課程結算本期並續約下個月';
}

function openPurchaseModal(course) {
  purchaseAsSheet.value = false;
  pendingMonthlyBooking.value = null;
  // in-app #374: convert-trial is count-based; never let a monthly trial fall into renew-monthly (it would copy ClassType=trial).
  if (course?.class_type === 'trial' && !isSessionMode(course)) {
    alert('月結制試聽尚不支援直接轉為正式課程，請聯絡工程人員協助，避免建立另一筆試聽。');
    return;
  }
  // convert-trial ignores package totals; a package-member trial must be handled in package settings first.
  if (course?.class_type === 'trial' && isPackageMember(course)) {
    alert('此試聽屬於多科共用方案，不能直接轉為正式課程；請先調整方案設定，避免方案堂數錯誤。');
    return;
  }
  // Local only for trial convert-trial and package set-total (distinct semantics from students purchase-batch).
  if (!isSessionMode(course)) {
    renewMonthlyCourse.value = course;
    renewMonthlyForm.value = {
      student_name: course?.student_name || '—',
      subject: course?.subject || 'Math',
      settlement_day: course?.settlement_day ?? null,
      monthly_sessions: course?.monthly_sessions ?? null,
      current_end_date: course?.end_date || course?.EndDate || null,
      months: 1,
      end_date: '',
      original_amount: estimateMonthlyRenewalCharge(course),
      preview_end_date: '',
    };
    renewMonthlyWarnings.value = [];
    showRenewMonthlyModal.value = true;
    loadRenewMonthlyPreview(course);
    return;
  }
  purchaseCourse.value = course;
  purchaseForm.value = {
    sessions: 8,
    start_date: localTodayYmd(),
    student_name: course?.student_name || '—',
    subject: course?.subject || 'Math',
    package_op: 'add',
    ...renewalAssignment(course, props.branchId),
    price_per_session: renewalSessionPrice(course),
  };
  if (course?.class_type === 'trial') {
    purchaseForm.value.start_date = nextManualSessionDate(course) || localTodayYmd();
  }
  showPurchaseModal.value = true;
}

/** Commercial renew/purchase entry: trial stays local (convert-trial); others deep-link to students. */
function openCommercialPurchaseEntry(course) {
  if (course?.class_type === 'trial') {
    openPurchaseModal(course);
    return;
  }
  // uiux #4659 step 7: a plain lesson-count renewal opens in the right sheet (same purchase-batch form as the
  // trial/package one); monthly and tutoring renewals keep their existing hop to 學生管理.
  if (isSessionMode(course) && course?.payment_type !== 'monthly' && !isTutoringCourse(course)) {
    openPurchaseModal(course);
    purchaseAsSheet.value = true;
    return;
  }
  goToStudentsCommercial(course, 'purchase');
}

function openPackageAdjustmentModal(course) {
  // Package set-total is not the same as students add-sessions; keep local modal.
  openPurchaseModal(course);
  if (!isPackageMember(course)) return;
  purchaseForm.value.package_op = 'set';
  purchaseForm.value.sessions = '';
}
watch(() => packageHistory.value.data, data => {
  const form = purchaseForm.value;
  if (data && showPurchaseModal.value && form.package_op === 'set' && form.sessions === '') form.sessions = data.total_sessions;
});

async function loadRenewMonthlyPreview(course) {
  return loadRenewMonthlyPreviewForEndDate(course);
}

const monthlyRenewal = useMonthlyRenewal({
  form: renewMonthlyForm,
  warnings: renewMonthlyWarnings,
  previewRequestId: renewMonthlyPreviewRequestId,
  isModalOpen: () => showRenewMonthlyModal.value,
  currentCourseId: () => renewMonthlyCourse.value?.id,
});
const loadRenewMonthlyPreviewForEndDate = monthlyRenewal.loadPreview;

function refreshRenewMonthlyPreview(endDate) {
  if (renewMonthlyCourse.value) loadRenewMonthlyPreviewForEndDate(renewMonthlyCourse.value, endDate);
}

function closeRenewMonthlyModal() {
  if (renewMonthlySubmitting.value) return;
  pendingMonthlyBooking.value = null;
  renewMonthlyPreviewRequestId.value += 1;
  showRenewMonthlyModal.value = false;
  renewMonthlyCourse.value = null;
}

async function submitPurchaseSessions() {
  if (purchaseSubmitting.value) return;
  const course = purchaseCourse.value;
  if (!course?.id) return;
  purchaseError.value = '';
  const { start_date: startDate, package_op: packageOp, price_per_session: pricePerSession, day_time_slots: slots } = purchaseForm.value;
  const sessions = Number(purchaseForm.value.sessions);
  const times = slots?.map(slot => ({ ...slot }));
  const form = purchaseForm.value;
  const replacement = form.replacement;
  const branch = props.branchId;
  const review = beginRenewalReview();
  const owns = () => review.owns() && pageVisible && showPurchaseModal.value && form === purchaseForm.value && props.branchId === branch;
  const isPackage = isPackageMember(course);
  if (!isPackage && (!Number.isInteger(sessions) || sessions <= 0)) {
    purchaseError.value = '請輸入正確堂數';
    return;
  }
  if (!isPackage && !startDate) {
    purchaseError.value = '請選擇新批次開始日期';
    return;
  }
  const timeError = isPackage ? '' : renewalTimeError(times);
  if (timeError) {
    purchaseError.value = timeError;
    return;
  }
  if (!isPackage && pricePerSession != null && (!Number.isFinite(pricePerSession) || pricePerSession < 0)) {
    purchaseError.value = '請輸入有效的單堂費用';
    return;
  }
  purchaseSubmitting.value = true;
  try {
    if (course?.class_type === 'trial') {
      const trialToken = await getAccessToken();
      if (!trialToken) {
        purchaseError.value = '請重新登入後再試';
        return;
      }
      const res = await authedFetch(`/api/v1/student-classes/${course.id}/convert-trial`, {
        method: 'POST',
        credentials: 'include',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
        },
        body: JSON.stringify({
          sessions,
          start_date: startDate,
          class_type: 'one_on_one',
        }),
      }, trialToken);
      const json = await res.json().catch(() => ({}));
      if (!res.ok) {
        const details = json?.conflicts?.map((c) => c.message).filter(Boolean).join(' ') || '';
        const actions = Array.isArray(json?.suggested_actions) ? json.suggested_actions : [];
        const actionLine = actions.length ? `\n下一步：${actions.slice(0, 3).join('；')}` : '';
        purchaseError.value = (details || json?.message || '試聽轉正式失敗') + actionLine;
        return;
      }
      showPurchaseModal.value = false;
      await loadCourses();
      const groupKey = course?.student_id != null ? `sid:${course.student_id}` : null;
      if (groupKey) {
        expandedStudentGroups.value = new Set([...expandedStudentGroups.value, groupKey]);
        focusedStudentKey.value = groupKey;
      }
      toastRef.value?.show?.({
        title: '試聽已轉為正式課程',
        description: json?.message || '試聽紀錄已保留，正式課程已建立。',
        variant: 'success',
        durationMs: 7000,
      });
      return;
    }
    if (isPackage) {
      const saved = await changePackage(packageOp === 'set' ? 'set' : 'add', sessions, owns);
      if (!saved || !owns()) return;
      toastRef.value?.show?.({ ...saved, variant: 'success', durationMs: 7000 });
      showPurchaseModal.value = false;
      await loadCourses();
      if (!pageVisible || props.branchId !== branch || purchaseForm.value !== form) return;
      const groupKey = course?.student_id != null ? 'sid:' + course.student_id : null;
      if (groupKey) {
        expandedStudentGroups.value = new Set([...expandedStudentGroups.value, groupKey]);
        focusedStudentKey.value = groupKey;
      }
      return;
    }

    const token = await getAccessToken();
    if (!token) {
      purchaseError.value = '請重新登入後再試';
      return;
    }
    const newCourse = await submitRenewalBatch({
      course, token, replacement, owns, request: authedFetch, ask: review.ask,
      body: {
        sessions, start_date: startDate, ...(times ? { day_time_slots: times } : {}),
        ...(pricePerSession == null ? {} : { price_per_session: pricePerSession }),
      },
    });
    if (!newCourse || branch !== props.branchId) return;
    const current = owns();
    if (current) showPurchaseModal.value = false;
    await reloadCoursesQuietly();
    if (!current || !pageVisible || form !== purchaseForm.value || branch !== props.branchId) return;
    const groupKey = course?.student_id != null ? `sid:${course.student_id}` : null;
    if (groupKey) {
      expandedStudentGroups.value = new Set([...expandedStudentGroups.value, groupKey]);
      focusedStudentKey.value = groupKey;
      await nextTick();
      if (!pageVisible || branch !== props.branchId || form !== purchaseForm.value) return;
      document.querySelector('[data-contract-id="' + newCourse.id + '"] .action-menu-trigger')?.focus();
    }
    toastRef.value?.show?.({
      title: '已建立續課批次',
      description: formatRenewSuccessMessage({
        kind: 'purchase',
        studentName: course?.student_name || '',
        subject: course?.subject_name || course?.subject || '',
        sessions: newCourse.session_count, scheduled: newCourse.created_sessions,
        firstDate: newCourse.first_session_date || '',
        lastDate: newCourse.last_session_date || '',
      }),
      variant: 'success',
      durationMs: 7000,
    });
  } catch (e) {
    if (owns() && !(isPackage && packageHistory.value.error === e?.message)) purchaseError.value = e?.message || '續課失敗，請稍後再試。';
  } finally {
    purchaseSubmitting.value = false;
  }
}

async function submitRenewMonthly(endDate) {
  if (renewMonthlySubmitting.value) return;
  if (!canSubmitMonthlyRenewal(renewMonthlyForm.value, endDate)) {
    alert('請先完成新一期期間預覽與月結核對。');
    return;
  }
  const course = renewMonthlyCourse.value;
  if (!course?.id) return;
  if (!endDate) {
    alert('請選擇新到期日或延長月數');
    return;
  }
  renewMonthlySubmitting.value = true;
  try {
    const result = await monthlyRenewal.submit(course, endDate);
    if (result.status === 'no-token') { alert('請重新登入後再試'); return; }
    if (result.status === 'error') { alert(result.message); return; }
    const { json, token } = result;
    showRenewMonthlyModal.value = false;
    const newCourse = json?.new_course || {};
    toastRef.value?.show?.({
      title: '已建立月結新一期',
      description: formatRenewSuccessMessage({
        kind: 'monthly',
        studentName: course?.student_name || '',
        subject: course?.subject_name || course?.subject || '',
      }),
      variant: 'success',
      durationMs: 7000,
    });
    await loadCourses();
    const pending = pendingMonthlyBooking.value;
    pendingMonthlyBooking.value = null;
    if (pending && newCourse.id) {
      try {
        const nextCourse = await loadNextMonthlyContract({ source: pending.source, targetId: Number(newCourse.id), date: pending.form.session_date, token });
        openManualSessionModal(nextCourse, { date: pending.form.session_date, start_time: pending.form.start_time });
      } catch (error) {
        alert(`新一期已建立；${error.message}。請從新合約排課，勿再次續約。`);
      }
    }
  } catch (e) {
    alert('續約失敗：' + (e?.message || '請稍後再試'));
  } finally {
    renewMonthlySubmitting.value = false;
  }
}

function openQuickAddSessionModal(course, prefill = null) {
  quickAddSessionCourse.value = course;
  quickAddBillingNotice.value = null;
  quickAddConflict.value = null;
  quickAddChecking.value = false;
  const prefillDate = prefill?.date ? String(prefill.date).slice(0, 10) : '';
  const prefillStart = prefill?.startTime ? normalizeTo30Min(String(prefill.startTime).slice(0, 5)) : '';
  let durationMinutes = Math.max(30, Math.round((Number(course?.duration_hours) || 2) * 60));
  if (prefill?.startTime && prefill?.endTime) {
    const [sh, sm] = String(prefill.startTime).slice(0, 5).split(':').map(Number);
    const [eh, em] = String(prefill.endTime).slice(0, 5).split(':').map(Number);
    const mins = (eh * 60 + em) - (sh * 60 + sm);
    if (Number.isFinite(mins) && mins >= 30) durationMinutes = mins;
  }
  quickAddSessionForm.value = {
    // 月結補登 is for a lesson already taught: start on today, not on the next future slot.
    session_date: prefillDate || (isMonthlyMode(course) ? todayYmd.value : nextManualSessionDate(course)),
    is_monthly: isMonthlyMode(course),
    start_time: prefillStart || normalizeTo30Min(course?.start_time || '16:00'),
    duration_minutes: durationMinutes,
    note: '',
    auto_approve: false,
    student_name: course?.student_name || '—',
    subject: course?.subject || 'Math',
  };
  showQuickAddSessionModal.value = true;
  runQuickAddCheck(course?.id);
}

let _quickAddCheckTimer = null;
function closeQuickAddSessionModal() {
  clearTimeout(_quickAddCheckTimer);
  _quickAddCheckTimer = null;
  quickAddCheckVersion += 1;
  quickAddCheckController?.abort();
  quickAddCheckController = null;
  quickAddChecking.value = false;
  showQuickAddSessionModal.value = false;
  restoreHandoffList();
}

async function runQuickAddCheck(courseIdOverride) {
  const courseId = courseIdOverride || quickAddSessionCourse.value?.id;
  if (!courseId) return;
  const form = quickAddSessionForm.value;
  const requestVersion = ++quickAddCheckVersion;
  // Disable submit during the debounce window as well as during the network
  // request; otherwise the previous check could briefly authorize new input.
  quickAddChecking.value = true;
  quickAddConflict.value = null;
  quickAddCheckController?.abort();
  quickAddCheckController = null;
  clearTimeout(_quickAddCheckTimer);
  const durationMinutes = Number(form.duration_minutes);
  const missing = !form.session_date || !form.start_time;
  if (missing || !Number.isInteger(durationMinutes) || durationMinutes < 30 || durationMinutes > 480) {
    quickAddChecking.value = false;
    quickAddConflict.value = { conflict_type: 'invalid_input', message: missing ? '請選擇上課日期和開始時間。' : '時長請填 30 到 480 分鐘的整數。' };
    return;
  }
  const body = JSON.stringify({ session_date: form.session_date, start_time: form.start_time, duration_minutes: durationMinutes });
  const failed = { conflict_type: 'check_failed', message: '暫時無法核對課表，請重新檢查。' };
  _quickAddCheckTimer = setTimeout(async () => {
    const controller = new AbortController();
    quickAddCheckController = controller;
    try {
      const token = await getAccessToken();
      if (requestVersion !== quickAddCheckVersion) return;
      if (!token) {
        quickAddConflict.value = { ...failed, message: '登入已逾時，請重新登入後再試。' };
        return;
      }
      const res = await authedFetch(`/api/v1/student-classes/${courseId}/add-session/check`, {
        method: 'POST', credentials: 'include',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body,
        signal: controller.signal,
      }, token);
      const json = await res.json().catch(() => ({}));
      if (requestVersion !== quickAddCheckVersion) return;
      const valid = res.ok && json?.conflict_type && (json.conflict_type !== 'none' || (json.can_add === true && typeof json.is_ended === 'boolean'));
      quickAddConflict.value = valid ? json : res.status === 422 && json?.message ? { ...failed, message: json.message } : failed;
    } catch (error) {
      if (error?.name === 'AbortError') return;
      if (requestVersion === quickAddCheckVersion) quickAddConflict.value = failed;
    } finally {
      if (requestVersion === quickAddCheckVersion) {
        quickAddConflict.value ??= failed;
        quickAddChecking.value = false;
      }
      if (quickAddCheckController === controller) quickAddCheckController = null;
    }
  }, 300);
}

async function submitQuickAddSession() {
  const course = quickAddSessionCourse.value;
  const checked = quickAddConflict.value;
  if (!course?.id || quickAddSaving.value || quickAddChecking.value || checked?.conflict_type !== 'none') return;
  const form = { ...quickAddSessionForm.value };
  quickAddSaving.value = true;
  try {
    const token = await getAccessToken();
    if (quickAddConflict.value !== checked || !showQuickAddSessionModal.value) return;
    if (!token) {
      alert('請重新登入後再試');
      return;
    }
    const res = await authedFetch(`/api/v1/student-classes/${course.id}/add-session`, {
      method: 'POST',
      credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({
        session_date: form.session_date,
        start_time: form.start_time,
        duration_minutes: Number(form.duration_minutes),
        note: form.note || null,
        auto_approve: !!form.auto_approve,
        expected_is_ended: checked.is_ended,
      }),
    }, token);
    const json = await res.json().catch(() => ({}));
    if (quickAddConflict.value !== checked || !showQuickAddSessionModal.value) {
      if (res.ok) await loadCourses();
      return;
    }
    if (!res.ok) {
      if (res.status === 409 && json?.error_code === 'SESSION_TIME_CHANGED') {
        quickAddConflict.value = { conflict_type: 'check_failed', message: json.message };
      } else if (res.status === 409 && json?.suggested_actions?.length) {
        quickAddConflict.value = json;
        runQuickAddCheck();
      } else {
        const details = json?.errors ? Object.values(json.errors || {}).flat().join(' ') : '';
        alert(details || json?.message || '補課失敗');
      }
      return;
    }
    closeQuickAddSessionModal();
    quickAddConflict.value = null;
    const movedFrom = String(json?.moved_from_date || '').slice(0, 10);
    let message = json?.message || '已更新月結堂次';
    if (!isMonthlyMode(course)) {
      const detail = movedFrom
        ? `已補登完成，已將原 ${movedFrom} 的堂次調整到新日期（總堂數不變）。`
        : (json?.no_total_increase ? '已補登完成（總堂數不變）。' : '已補登完成。');
      message = [json?.message, detail].filter(Boolean).join('\n');
    }
    alert(message);
    await loadCourses();
  } catch (e) {
    alert('補課失敗：' + (e?.message || '請稍後再試'));
  } finally {
    quickAddSaving.value = false;
  }
}
// ----- Leave (請假) -----
function openManualSessionModal(course, prefill = null) {
  const courseId = courseIdForAction(course);
  if (!courseId) { alert('課程資料缺少識別碼，請重新整理後再試'); return; }
  manualSessionCourse.value = { ...course, id: courseId };
  manualSessionCheck.value = null;
  const prefillDate = prefill?.date ? String(prefill.date).slice(0, 10) : '';
  const prefillStart = prefill?.startTime ? String(prefill.startTime).slice(0, 5) : '';
  manualSessionForm.value = {
    session_date: prefillDate || nextManualSessionDate(course),
    start_time: prefillStart || String(course.start_time || '16:00').slice(0, 5),
  };
  showManualSessionModal.value = true;
  runManualSessionCheck();
}

/** 衝堂提示「打開那堂課」：已載入就直接開；否則以學生名篩選後由 pendingLessonsCourseId 開啟。 */
function openConflictBlockerCourse(blocker) {
  const id = Number(blocker?.course_id) || 0;
  if (!id) return;
  closeManualSessionModal();
  closeSessionEdit();
  const loaded = courses.value.find((c) => c.id === id);
  if (loaded) { openCourseManager(loaded, 'sessions'); return; }
  pendingLessonsCourseId.value = id;
  pendingLessonSessionId.value = null;
  if (blocker.student_name) filters.value.name = String(blocker.student_name).slice(0, 40);
  loadCourses(1);
}

function closeManualSessionModal() {
  manualSessionCheckVersion += 1;
  manualSessionCheckController?.abort();
  manualSessionCheckController = null;
  manualSessionChecking.value = false;
  showManualSessionModal.value = false;
  restoreHandoffList();
}

/** A handoff loaded only that student's courses; bring the filtered list back (#382). */
function restoreHandoffList() {
  if (!handoffNarrowedList.value) return;
  handoffNarrowedList.value = false;
  loadCourses(1);
}

function backfillFromManualSession() {
  const course = manualSessionCourse.value;
  if (!course || !isMonthlyMode(course) || course.status === 'inactive' || manualSessionSubmitting.value) return;
  closeManualSessionModal();
  openQuickAddSessionModal(course);
}

function viewManualSessionHistory() {
  const course = manualSessionCourse.value;
  if (!course || !isMonthlyMode(course) || manualSessionSubmitting.value) return;
  closeManualSessionModal();
  return viewCourseSessionHistory(course);
}

function viewQuickAddHistory() {
  const course = quickAddSessionCourse.value;
  if (!course) return;
  closeQuickAddSessionModal();
  return viewCourseSessionHistory(course);
}

function renewFromQuickAdd() {
  const course = quickAddSessionCourse.value;
  closeQuickAddSessionModal();
  if (course) openCommercialPurchaseEntry(course);
}

function viewCourseSessionHistory(course) {
  showCancelledSessions.value = new Set([...showCancelledSessions.value, course.id]);
  return openCourseManager(course, 'sessions');
}

async function selectNextMonthlyContract(targetId) {
  const source = manualSessionCourse.value;
  if (!source || manualSessionChecking.value || manualSessionSubmitting.value || !manualSessionCheck.value?.next_period) return;
  const form = { ...manualSessionForm.value };
  if (!targetId) {
    closeManualSessionModal();
    openPurchaseModal(source);
    pendingMonthlyBooking.value = { source, form };
    return;
  }
  if (!manualSessionCheck.value.next_period.candidates.some((candidate) => Number(candidate.id) === Number(targetId))) return;
  manualSessionSubmitting.value = true;
  try {
    const { data: { session } } = await supabase.auth.getSession();
    const nextCourse = await loadNextMonthlyContract({ source, targetId: Number(targetId), date: form.session_date, token: session?.access_token });
    if (!showManualSessionModal.value || manualSessionCourse.value !== source || manualSessionForm.value.session_date !== form.session_date) return;
    closeManualSessionModal();
    openManualSessionModal(nextCourse, { date: form.session_date, start_time: form.start_time });
  } catch (error) {
    manualSessionCheck.value = { can_add: false, message: error.message };
  } finally {
    manualSessionSubmitting.value = false;
  }
}

function editManualSessionCourse() {
  const course = manualSessionCourse.value;
  showManualSessionModal.value = false;
  if (!course?.id) return;
  if (courseManagerOpen.value) {
    courseManagerCourse.value = course;
    courseManagerTab.value = 'settings';
    editCourse(course, { openModal: false });
    return;
  }
  editCourse(course);
}

function openPackageConversion(course) {
  packageConversionCourse.value = course;
  packageConversionForm.value = {
    name: `${course?.student_name || '學生'}多科共用方案`,
    subject_name: '',
    teacher_id: '',
  };
  packageConversionSubmitting.value = false;
  packageConversionSnapshot = JSON.stringify(packageConversionForm.value);
  showPackageConversionModal.value = true;
}
let packageConversionSnapshot = '';
const { requestClose: requestClosePackageConversion } = useEditDialogCloseGuard({
  isOpen: () => showPackageConversionModal.value && !packageConversionSubmitting.value,
  isDirty: () => JSON.stringify(packageConversionForm.value) !== packageConversionSnapshot,
  ask: () => askDiscardChanges('共用方案的內容有修改，還沒建立。'),
  close: () => { showPackageConversionModal.value = false; },
});

async function submitPackageConversion() {
  const course = packageConversionCourse.value;
  const form = packageConversionForm.value;
  const courseId = Number(course?.id ?? course?.ID ?? 0);
  if (!courseId || !form.name.trim() || !form.subject_name || !form.teacher_id) {
    alert('請填寫方案名稱、第二科目與老師');
    return;
  }
  if (!await askConfirm({ title: '建立共用方案？', message: '原合約與已收款紀錄會保留，不會再次收費。', confirmLabel: '建立共用方案' })) return;
  packageConversionSubmitting.value = true;
  try {
    const result = await convertSingleCourseToPackage(courseId, {
      name: form.name.trim(),
      additional_subject: { subject_name: form.subject_name, teacher_id: Number(form.teacher_id) },
    });
    showPackageConversionModal.value = false;
    await loadCourses();
    alert(`${result?.message || '已轉成多科共用方案'}\n${result?.next_step || ''}`);
  } catch (error) {
    alert(error?.message || '建立共用方案失敗，資料未變更');
  } finally {
    packageConversionSubmitting.value = false;
  }
}

async function runManualSessionCheck() {
  const course = manualSessionCourse.value;
  const form = manualSessionForm.value;
  const courseId = courseIdForAction(course);
  if (!courseId || !form.session_date || !form.start_time) {
    manualSessionCheck.value = { can_add: false, message: '課程資料不完整，請重新整理後再試' };
    return;
  }
  const requestVersion = ++manualSessionCheckVersion;
  manualSessionCheckController?.abort();
  const controller = new AbortController();
  manualSessionCheckController = controller;
  manualSessionChecking.value = true;
  try {
    const token = await getAccessToken();
    if (!token) throw new Error('請先登入');
    const res = await authedFetch(`/api/v1/student-classes/${courseId}/manual-sessions/check`, {
      method: 'POST', credentials: 'include',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ session_date: form.session_date, start_time: form.start_time }),
      signal: controller.signal,
    }, token);
    const result = await res.json().catch(() => ({ can_add: false, message: '檢查失敗' }));
    if (requestVersion !== manualSessionCheckVersion) return;
    manualSessionCheck.value = result;
  } catch (e) {
    if (e?.name === 'AbortError') return;
    if (requestVersion !== manualSessionCheckVersion) return;
    manualSessionCheck.value = { can_add: false, message: e?.message || '檢查失敗' };
  } finally {
    if (requestVersion === manualSessionCheckVersion) manualSessionChecking.value = false;
    if (manualSessionCheckController === controller) manualSessionCheckController = null;
  }
}

async function onBatchBooked({ count, replayed }) {
  const restoringList = handoffNarrowedList.value;
  closeManualSessionModal();
  showCreationBanner(replayed ? '這批課已在課表中' : `已排入 ${count} 堂課`);
  if (!restoringList) await loadCourses();
}

async function submitManualSession() {
  const course = manualSessionCourse.value;
  const form = manualSessionForm.value;
  const courseId = courseIdForAction(course);
  const check = manualSessionCheck.value;
  if (!courseId || !check?.can_add || manualSessionChecking.value || manualSessionSubmitting.value) return;
  // Send only what was on screen at the click: a later preview must not replace the lesson the director agreed to give up.
  const body = JSON.stringify({
    session_date: form.session_date,
    start_time: form.start_time,
    expected_gives_up: Array.isArray(check.gives_up_slots) ? check.gives_up_slots : [],
  });
  const version = manualSessionCheckVersion;
  const branchId = props.branchId;
  const sameVisit = () => showManualSessionModal.value && version === manualSessionCheckVersion
    && manualSessionCourse.value === course && props.branchId === branchId;
  manualSessionSubmitting.value = true;
  try {
    const token = await getAccessToken();
    if (!token) throw new Error('請先登入');
    if (!sameVisit()) throw new Error('排課視窗已關閉或換了內容，這一堂沒有建立');
    const res = await authedFetch(`/api/v1/student-classes/${courseId}/manual-sessions`, {
      method: 'POST', credentials: 'include',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body,
    }, token);
    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      if (!sameVisit()) throw new Error(json?.message || '這一堂沒有建立');
      manualSessionCheck.value = json;
      return;
    }
    if (sameVisit()) closeManualSessionModal();
    alert(json.created === false ? '這一堂已存在，未重複建立。' : '下一堂已建立，已加入課表。');
    await loadCourses();
  } catch (e) {
    alert(e?.message || '建立手動排課失敗');
  } finally {
    manualSessionSubmitting.value = false;
  }
}

const showLeaveModal = ref(false);
const leaveCourse = ref(null);
const leaveForm = ref({
  student_id: '', student_name: '', subject: '', teacher_id: '', day_of_week: 1,
  start_time: '', end_time: '', duration_hours: 2, class_type: 'one_on_one',
  schedule_date: '', course_id: null, reason: ''
});
const RETRO_LEAVE_STATUSES = new Set(['completed', 'attended', 'late', 'excused', 'absent']);
const getLeaveSessionOptionsForCourse = (course) => {
  const cid = String(course?.id ?? '');
  const rows = classSessionsByCourse.value[cid];
  if (!Array.isArray(rows) || rows.length === 0) {
    const fallbackDates = sessions(course);
    return fallbackDates.map((date, i) => ({ date, index: i + 1, isRetro: false, session_id: null, start_time: null }));
  }

  const options = [];
  rows.forEach((row, idx) => {
    if (row?.isProjected) return;
    const status = String(row?.status || '').toLowerCase();
    if (['cancelled', 'leave', 'leave_adjusted'].includes(status)) return;
    const date = String(row?.date || '').slice(0, 10);
    if (!date) return;
    const isRetro = RETRO_LEAVE_STATUSES.has(status);
    const startTime = String(row?.startTime || '').slice(0, 5);
    options.push({
      date,
      index: idx + 1,
      isRetro,
      session_id: row?.id || null,
      start_time: startTime || null,
      end_time: row?.endTime || null,
      label: startTime ? `${date} ${startTime}` : date,
    });
  });
  return options;
};
const leaveSessionOptions = computed(() => {
  const c = leaveCourse.value;
  if (!c) return [];
  return getLeaveSessionOptionsForCourse(c);
});
const isSelectedRetroLeave = computed(() => {
  const sid = leaveForm.value.session_id;
  const date = leaveForm.value.schedule_date;
  if (!date && !sid) return false;
  return leaveSessionOptions.value.some((opt) => {
    if (sid && opt.session_id) return opt.session_id === sid && opt.isRetro;
    return opt.date === date && opt.isRetro;
  });
});
const selectedLeaveOption = computed(() => {
  const sid = leaveForm.value.session_id;
  const date = leaveForm.value.schedule_date;
  return leaveSessionOptions.value.find((opt) => {
    if (sid && opt.session_id) return opt.session_id === sid;
    return opt.date === date;
  }) || null;
});
const leaveCascadePlan = ref(null);
const leaveCascadePlanLoading = ref(false);
const leavePreviewError = ref('');
const leaveSubmitting = ref(false);
const leavePreviewSuccessKey = ref('');
let leavePreviewVersion = 0;
const leaveRequestKey = computed(() => JSON.stringify([props.branchId, props.userRole, leaveForm.value]));
const leavePreviewReady = computed(() => Boolean(leaveCascadePlan.value && !leaveCascadePlanLoading.value
  && !leavePreviewError.value && leavePreviewSuccessKey.value === leaveRequestKey.value));

function formatLeavePreviewDate(ymd) {
  const s = String(ymd || '').slice(0, 10);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) return s;
  return `${s.slice(5, 7)}/${s.slice(8, 10)}`;
}

function buildLeaveCascadeImpactItems(baseItems, plan) {
  const items = [...baseItems];
  if (!plan) return items;
  const policy = String(plan.policy || 'KEEP_FUTURE_DATES_APPEND_TAIL');
  if (policy === 'KEEP_FUTURE_DATES_APPEND_TAIL' || plan.future_dates_unchanged) {
    items.push('未來既有上課日期與時間維持不變');
  }
  const next = plan.next_billable_session;
  if (next && next.date) {
    const ord = next.ordinal != null ? `第 ${next.ordinal} 堂` : '下一堂';
    items.push(`下一堂：${formatLeavePreviewDate(next.date)}（${ord}）`);
  }
  const vacated = Array.isArray(plan.vacated) ? plan.vacated : [];
  if (vacated.length && policy === 'SHIFT_FUTURE_DATES_APPEND_TAIL') {
    items.push(
      `（整體順延）原定上課日將被空出：${vacated.map(formatLeavePreviewDate).join('、')}`,
    );
  }
  const moves = Array.isArray(plan.moves) ? plan.moves : [];
  if (moves.length && policy === 'SHIFT_FUTURE_DATES_APPEND_TAIL') {
    const sample = moves
      .slice(0, 4)
      .map((m) => `${formatLeavePreviewDate(m.from)}→${formatLeavePreviewDate(m.to)}`)
      .join('、');
    const more = moves.length > 4 ? `…共 ${moves.length} 堂改期` : '';
    items.push(`後續堂次改期：${sample}${more}`);
  }
  if (plan.append) {
    items.push(`尾堂補上：${formatLeavePreviewDate(plan.append)}（課程結束日→${formatLeavePreviewDate(plan.extended_end_date || plan.append)}）`);
  }
  return items;
}

const leaveImpactPreview = computed(() => {
  const form = leaveForm.value;
  if (!form.schedule_date) return null;
  if (leaveCascadePlan.value?.applicable === true) return {
    title: '請假與續約順延影響預覽', summary: `${form.student_name || '學生'}｜${form.schedule_date}`,
    items: successorImpactItems(leaveCascadePlan.value), blockers: leaveCascadePlan.value.blockers,
  };
  const retro = isSelectedRetroLeave.value;
  const option = selectedLeaveOption.value;
  const label = option?.label || `${form.schedule_date} ${form.start_time || ''}`.trim();
  const baseItems = retro
    ? [
        '會沖回該堂已扣堂數，並重新計算課程剩餘堂數',
        '會作廢該堂出缺勤與學習評量紀錄',
        isMonthlyMode(leaveCourse.value)
          ? '月結課程只標記本堂請假；未來日期與合約結束日不變，不補尾'
          : '未來既有上課日不變，僅於尾端補上堂次',
      ]
    : [
        '本堂會標記為請假，不扣堂數',
        isMonthlyMode(leaveCourse.value)
          ? '月結課程未來日期與合約結束日不變，不補尾'
          : '未來既有上課日不變，僅於尾端補上堂次',
        '該堂不需要填寫學習評量',
      ];
  const items = buildLeaveCascadeImpactItems(baseItems, leaveCascadePlan.value);
  if (leaveCascadePlanLoading.value) {
    items.push('正在計算尾堂補上日期…');
  }
  return {
    title: retro ? '補請假高風險影響預覽' : '請假送出前影響預覽',
    summary: `${form.student_name || '學生'}｜${getSubjectLabel(form.subject)}｜${label}`,
    items,
  };
});

async function refreshLeaveCascadePreview() {
  const form = { ...leaveForm.value };
  const version = ++leavePreviewVersion;
  const key = leaveRequestKey.value;
  const owns = () => showLeaveModal.value && version === leavePreviewVersion && key === leaveRequestKey.value;
  leaveCascadePlan.value = null;
  leavePreviewSuccessKey.value = '';
  leavePreviewError.value = '';
  if (!form.course_id || !form.schedule_date || !showLeaveModal.value) return;
  leaveCascadePlanLoading.value = true;
  try {
    const token = await getAccessToken();
    if (!token) throw new Error('請重新登入後再試');
    if (!owns()) return;
    if (!isSelectedRetroLeave.value) {
      const plan = await previewSuccessorLeave({ role: props.userRole, sessionId: form.session_id,
        courseId: form.course_id, date: form.schedule_date, start: form.start_time, branchId: props.branchId, token });
      if (!owns()) return;
      if (plan) {
        leaveCascadePlan.value = plan;
        if (!plan.eligible) leavePreviewError.value = plan.apply_enabled === false
          ? '續約順延目前尚未開放，這次沒有變更課程。'
          : '請先處理下列阻擋原因，再重新預覽';
        leavePreviewSuccessKey.value = key;
        return;
      }
    }
    const res = await authedFetch('/api/v1/schedules/leave-cascade-preview', {
      method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ student_course_id: form.course_id, schedule_date: form.schedule_date, class_session_id: form.session_id || undefined }),
    }, token);
    const plan = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(plan.message || '無法取得請假影響預覽');
    if (!owns()) return;
    if (plan.policy !== 'KEEP_FUTURE_DATES_APPEND_TAIL' || plan.leave_session_date !== form.schedule_date
      || plan.future_dates_unchanged !== true || !Array.isArray(plan.moves) || plan.moves.length) throw new Error('請假影響預覽資料不完整，請重試');
    leaveCascadePlan.value = plan;
    leavePreviewSuccessKey.value = key;
  } catch (error) {
    if (owns()) leavePreviewError.value = error.message || '無法取得請假影響預覽';
  } finally { if (version === leavePreviewVersion) leaveCascadePlanLoading.value = false; }
}
async function openLeave(c) {
  await ensureCompletedSessionDatesLoaded(c);
  const opts = getLeaveSessionOptionsForCourse(c);
  if (!opts || opts.length === 0) {
    alert('此課程無可請假堂次（請確認開課日與排課設定）。');
    return;
  }
  const first = opts[0];
  leaveCourse.value = c;
  leaveForm.value = {
    student_id: c.student_id,
    student_name: c.student_name || '—',
    subject: c.subject,
    teacher_id: c.teacher_id || null,
    day_of_week: dayOfWeekFromDate(first.date),
    start_time: first.start_time || c.start_time || '16:00',
    end_time: first.end_time || c.end_time || computeEndTime(first.start_time || c.start_time || '16:00', c.duration_hours ?? 2),
    duration_hours: c.duration_hours ?? 2,
    class_type: c.class_type || 'one_on_one',
    schedule_date: first.date || '',
    session_id: first.session_id || null,
    course_id: c.id,
    reason: ''
  };
  showLeaveModal.value = true;
  await refreshLeaveCascadePreview();
}
async function submitLeave() {
  if (leaveSubmitting.value) return;
  if (!leavePreviewReady.value) { leavePreviewError.value ||= '請先取得最新請假影響預覽'; return; }
  if (!leaveForm.value.schedule_date) return;
  const branchId = Number(props.branchId) || 0;
  if (!branchId) { alert('請先選擇分校'); return; }
  const form = { ...leaveForm.value };
  const key = leaveRequestKey.value;
  const isRetro = isSelectedRetroLeave.value;
  leaveSubmitting.value = true;

  try {
    const token = await getAccessToken();
    if (!token) {
      alert('請假登記失敗：請重新登入後再試');
      return;
    }

    if (!showLeaveModal.value || key !== leaveRequestKey.value || !leavePreviewReady.value) return;
    if (leaveCascadePlan.value?.applicable === true) {
      try { await applySuccessorLeave(leaveCascadePlan.value, { token }); }
      catch (error) {
        leaveCascadePlan.value = null;
        leavePreviewSuccessKey.value = '';
        leavePreviewError.value = '請重新取得預覽後再確認';
        throw error;
      }
      showLeaveModal.value = false;
      leaveCourse.value = null;
      await loadCourses();
      toastRef.value?.show?.({ title: '請假與續約順延已完成', variant: 'success', durationMs: 4000 });
      return;
    }
    if (isRetro) {
      const retroPayload = {
        student_course_id: form.course_id,
        class_session_id: form.session_id || undefined,
        session_date: form.schedule_date,
        reason: form.reason || '',
      };
      const res = await authedFetch('/api/v1/schedules/retro-leave', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(retroPayload)
      }, token);
      if (res.ok) {
        const json = await res.json().catch(() => ({}));
        const monthly = json?.leave_mode === 'monthly_bounded' || isMonthlyMode(leaveCourse.value);
        const classKey = String(form.course_id || '');
        const normalized = normalizeClassSessionsPayload({ data: json?.class_sessions || [] });
        if (classKey && Array.isArray(normalized.byClass[classKey])) {
          classSessionsByCourse.value = {
            ...classSessionsByCourse.value,
            [classKey]: normalized.byClass[classKey]
          };
        }
        showLeaveModal.value = false;
        leaveCourse.value = null;
        alert(monthly
          ? '補請假完成：本堂已標記請假，月結日期區間不變，未補尾'
          : '補請假完成：堂數已沖回');
        await loadCourses();
        return;
      }
      const errBody = await res.json().catch(() => ({}));
      alert('補請假失敗：' + (errBody.message || res.statusText || '請稍後再試'));
      return;
    }

    const payload = {
      student_id: form.student_id,
      teacher_id: form.teacher_id || null,
      subject: form.subject,
      day_of_week: form.day_of_week,
      start_time: form.start_time,
      end_time: form.end_time,
      duration_hours: form.duration_hours || 2,
      class_type: form.class_type || 'one_on_one',
      status: 'leave',
      type: 'normal',
      deduction: 0,
      branch_id: branchId,
      schedule_date: form.schedule_date,
      student_course_id: form.course_id
    };
    const res = await authedFetch('/api/v1/schedules', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(payload)
    }, token);
    if (res.ok) {
      const json = await res.json().catch(() => ({}));
      const monthly = json?.leave_mode === 'monthly_bounded' || isMonthlyMode(leaveCourse.value);
      const classKey = String(form.course_id || '');
      const normalized = normalizeClassSessionsPayload({ data: json?.class_sessions || [] });
      if (classKey && Array.isArray(normalized.byClass[classKey])) {
        classSessionsByCourse.value = {
          ...classSessionsByCourse.value,
          [classKey]: normalized.byClass[classKey]
        };
      }
      showLeaveModal.value = false;
      leaveCourse.value = null;
      const undoScheduleId = Number(json?.undo?.schedule_id || 0);
      const undoWindowSec = Number(json?.undo?.undo_window_seconds || 30);
      const canUndo = undoScheduleId > 0 && Number.isFinite(undoWindowSec) && undoWindowSec > 0;
      if (canUndo) {
        toastRef.value?.show?.({
          title: '請假已送出',
          description: monthly
            ? `本堂已請假（未來日期與合約結束日不變，不補尾），${undoWindowSec} 秒內可復原`
            : `本堂已請假（未來日期不變，已補尾堂），${undoWindowSec} 秒內可復原`,
          variant: 'success',
          durationMs: undoWindowSec * 1000,
          undoDescription: '已撤銷請假，尾堂已回復',
          onUndo: async () => {
            const undoRes = await authedFetch(`/api/v1/schedules/${undoScheduleId}/undo-leave`, {
              method: 'POST',
              credentials: 'include',
              headers: { 'Accept': 'application/json' },
            }, token);
            const undoJson = await undoRes.json().catch(() => ({}));
            if (!undoRes.ok) {
              throw new Error(undoJson?.message || '撤銷請假失敗');
            }
            await loadCourses();
          },
        });
      } else {
        toastRef.value?.show?.({
          title: '請假已送出',
          description: monthly
            ? '本堂已請假（未來日期與合約結束日不變，不補尾）'
            : '本堂已請假（未來日期不變，已補尾堂）',
          variant: 'success',
          durationMs: 4000,
        });
      }
      await loadCourses();
      return;
    }
    const errBody = await res.json().catch(() => ({}));
    alert('請假登記失敗：' + (errBody.message || res.statusText || '請稍後再試'));
    return;
  } catch (e) {
    alert('請假登記失敗：' + (e?.message || '請稍後再試'));
    return;
  } finally { leaveSubmitting.value = false; }
}

// A bulk-leave row skipped because its make-up lesson lands on the renewal: the same preview, confirm, apply as a single leave.
async function shiftSkippedBulkLeave(skip) {
  if (skip.shiftPending) return;
  skip.shiftPending = true;
  skip.shiftNote = '';
  try {
    const outcome = await leaveWithRenewalShift({
      role: props.userRole, sessionId: skip.class_session_id, token: await getAccessToken(),
      ask: (message) => askConfirm({ title: '改用續約順延？', message, confirmLabel: '確認順延' }),
      onBlocked: (plan) => { skip.shiftNote = '這堂不能續約順延，沒有變更：' + plan.blockers.map((b) => b.message).join('；'); },
    });
    if (outcome === 'ordinary') skip.shiftNote = '這堂不適用續約順延，沒有變更。請改用單堂請假或調課。';
    if (outcome === 'done') { skip.shifted = true; await loadCourses(); }
  } catch (e) {
    skip.shiftNote = '續約順延失敗，沒有變更：' + (e?.message || '請稍後再試');
  } finally {
    skip.shiftPending = false;
  }
}

// ----- Reschedule (調課) -----
async function submitBulkLeave() {
  const branchId = Number(props.branchId) || 0;
  if (!branchId) { alert('請先選擇分校'); return; }
  if (!bulkLeaveForm.value.start_date || !bulkLeaveForm.value.end_date) return;
  bulkLeaveSubmitting.value = true;
  bulkLeaveResult.value = null;
  try {
    const token = await getAccessToken();
    if (!token) { alert('請重新登入'); bulkLeaveSubmitting.value = false; return; }
    const res = await authedFetch('/api/v1/schedules/bulk-leave', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({
        branch_id: branchId,
        start_date: bulkLeaveForm.value.start_date,
        end_date: bulkLeaveForm.value.end_date,
      })
    }, token);
    const json = await res.json().catch(() => ({}));
    if (res.ok) {
      bulkLeaveResult.value = json;
      await loadCourses();
    } else {
      alert('批次請假失敗：' + (json.message || res.statusText));
    }
  } catch (e) {
    alert('批次請假失敗：' + (e?.message || '請稍後再試'));
  } finally {
    bulkLeaveSubmitting.value = false;
  }
}

watch(leaveRequestKey, () => { if (!leaveSubmitting.value) void refreshLeaveCascadePreview(); });
watch(() => showLeaveModal.value, (open) => {
  if (!open) {
    leavePreviewVersion++;
    leavePreviewSuccessKey.value = '';
    leaveCascadePlan.value = null;
    leaveCascadePlanLoading.value = false;
  }
});

function canRebalance(c) {
  return c?.package_can_rebalance === true && isPackageMember(c) && canQuickAddSession(c)
    && c.status !== 'inactive' && !effectiveClosedReason(c)
    && ['director', 'admin', 'super_admin'].includes(props.userRole);
}

function canQuickAddSession(c) {
  if (classificationUnknown(c)) return false;
  if (!isSessionMode(c)) return false;
  if (canMakeupClosedCourse(c)) return true;
  if (c.status === 'inactive') return false;
  if (effectiveClosedReason(c)) return false;
  return true;
}

function quickAddDisabledReason(c) {
  if (classificationUnknown(c)) return UNKNOWN_CLASSIFICATION_HINT;
  if (!isSessionMode(c)) return '僅堂數制課程可補課';
  if (canMakeupClosedCourse(c)) return '';
  const closed = effectiveClosedReason(c);
  if (c?.settlement_locked_at || closed === 'settled' || closed === 'settled_pending' || closed === 'usage_settled' || closed === 'contract_amended') return '已結算課程無法補課';
  if (closed === 'waived') return '確認不收課程無法補課';
  if (closed === 'refunded') return '已退費課程無法補課';
  if (closed === 'completed') return '已完課課程無法補課';
  if (c.status === 'inactive') return '課程已暫停，請先恢復後再補課';
  return '';
}

const courseRowClass = (c) => {
  if (c.status !== 'inactive') return {};
  const reason = effectiveClosedReason(c);
  if (reason === 'settled' || reason === 'settled_pending' || reason === 'waived' || reason === 'contract_amended' || reason === 'completed') return { 'course-settled': true };
  return { 'course-paused': true };
};
const getSubjectLabel = (val) => getSubjectText(val);
const classTypeLabel = (type) => {
  const map = { one_on_one: '一對一', one_on_two: '一對二', one_on_three: '一對三', tutoring: '輔導', trial: '試聽' };
  return map[type] || type;
};
const courseMemo = (course) => {
  const text = String(course?.memo ?? course?.Memo ?? '').trim();
  return text || '';
};
const coursePaymentSummary = (course) => course?.latest_payment_summary || null;
const formatPaymentSummary = (summary) => {
  if (!summary) return '';
  const parts = [];
  if (summary.payment_date) parts.push(`日期 ${summary.payment_date}`);
  if (summary.amount !== null && summary.amount !== undefined && summary.amount !== '') {
    parts.push(`金額 $${formatMoney(summary.amount)}`);
  }
  if (summary.account_last5) parts.push(`後5碼 ${summary.account_last5}`);
  if (summary.note) parts.push(`備註 ${summary.note}`);
  if (summary.status === 'pending') parts.push(REPORT_STATUS_LABELS.pending);
  return parts.join(' · ') || '已有繳費回報';
};

const CLASS_CAPACITY = { one_on_one: 1, one_on_two: 2, one_on_three: 3, tutoring: 4, trial: 1 };
function getCapacityForClassType(type) { return CLASS_CAPACITY[type] ?? 1; }
const dayLabel = (d) => ['', '週一', '週二', '週三', '週四', '週五', '週六', '週日'][d] || '';

const SESSION_INFER_SKIP = new Set(['cancelled', 'leave_adjusted']);

function sessionsRowsForCourse(course) {
  const cid = String(course?.id ?? course?.ID ?? '');
  const rows = classSessionsByCourse.value[cid];
  return Array.isArray(rows) ? rows : [];
}

/** 同一天已排多個不同開始時間（與下方上課日期列表一致） */
function hasMultiStartSameCalendarDay(rows) {
  const byDate = new Map();
  for (const r of rows) {
    const st = String(r.status || '').toLowerCase();
    if (SESSION_INFER_SKIP.has(st)) continue;
    const d = String(r.date || '').slice(0, 10);
    if (!d || !r.startTime) continue;
    if (!byDate.has(d)) byDate.set(d, new Set());
    byDate.get(d).add(String(r.startTime).slice(0, 5));
  }
  for (const starts of byDate.values()) {
    if (starts.size >= 2) return true;
  }
  return false;
}

function diffMinutesStartEnd(startRaw, endRaw) {
  const parse = (t) => {
    const s = String(t || '').slice(0, 5);
    const [h, m] = s.split(':').map(Number);
    return (Number(h) || 0) * 60 + (Number(m) || 0);
  };
  let diff = parse(endRaw) - parse(startRaw);
  if (diff <= 0) diff += 24 * 60;
  return diff;
}

/** 由已載入的 ClassSession 推斷固定 (星期幾, 開始) 時段（不含取消堂） */
function distinctDowStartSlotsFromSessions(course, rows) {
  const globalDur = Number(course?.duration_hours) || 2;
  const map = new Map();
  for (const r of rows) {
    const st = String(r.status || '').toLowerCase();
    if (SESSION_INFER_SKIP.has(st)) continue;
    const d = String(r.date || '').slice(0, 10);
    if (!d || !r.startTime) continue;
    const dow = dayOfWeekFromDate(d);
    const start = String(r.startTime).slice(0, 5);
    const key = `${dow}|${start}`;
    let dur = globalDur;
    if (r.endTime) {
      const mins = diffMinutesStartEnd(r.startTime, r.endTime);
      if (mins >= 30) dur = Math.max(0.5, Math.round(mins / 30) / 2);
    }
    if (!map.has(key)) {
      map.set(key, { day: dow, start, dur });
    } else {
      const cur = map.get(key);
      map.set(key, { ...cur, dur: Math.max(Number(cur.dur) || 0, dur) });
    }
  }
  return [...map.values()].sort((a, b) => a.day - b.day || a.start.localeCompare(b.start));
}

/** 每段一行（同日多時段會多行），供「時段」欄位顯示；以契約 day_time_slots 為準 */
const formatDayTimeSlotLines = (course) => {
  const slots = Array.isArray(course?.day_time_slots) ? course.day_time_slots : [];
  const globalDur = Number(course?.duration_hours) || 2;
  const normalized = slots
    .map((s) => ({
      day: Number(s?.day || 0),
      start: String(s?.start_time || '').slice(0, 5),
      dur: Number(s?.duration_hours || 0) || globalDur,
    }))
    .filter((s) => s.day >= 1 && s.day <= 7 && s.start)
    .sort((a, b) => a.day - b.day || a.start.localeCompare(b.start));

  const allSameDur = new Set(normalized.map((s) => s.dur)).size <= 1;
  return normalized.map((s) => {
    const end = computeEndTime(s.start, s.dur) || '';
    const durSuffix = !allSameDur ? ` ${s.dur}h` : '';
    return `${dayLabel(s.day)} ${s.start}~${end}${durSuffix}`;
  });
};

const formatDayTimeSlots = (course) => formatDayTimeSlotLines(course).join('、');

// 與學生管理共用單一費用邏輯（Single Source of Truth）
// #4991 step 4a: unit price and unit from the server's price in force (the one bills use), not the browser's own reading of Rate.
const sessionPrice = (c) => courseUnitPrice(c).price;
const totalPrice = (c) => getCourseTotalFee(c);
// 月結制：已上堂費用 = 實際已上堂數 × 每堂費用（月結無預購堂數，用 completed count）
const isMonthlyMode = isMonthlyPaymentType;
// The server's sum of lessons held x the price on each lesson's date; an older payload falls back to the local estimate.
const monthlyAttendedFee = (c) => c?.held_lessons_amount ?? Math.round(getPerSessionFee(c) * getCompletedSessionCount(c));

// 堂次篩選（in-app #571）：全部／已上／未上／請假缺席；只影響下方日期列，不影響行事曆與堂數。
const sessionChipFilter = ref('all');

// 備註開關（預設關閉，截圖給家長時保持乾淨）
const showSessionNotes = ref(localStorage.getItem('cm_show_notes') === '1');
const toggleSessionNotes = () => {
  showSessionNotes.value = !showSessionNotes.value;
  localStorage.setItem('cm_show_notes', showSessionNotes.value ? '1' : '0');
};

const groupCoursesByStudent = (list = []) => {
  const grouped = [];
  const groupedMap = new Map();
  for (const c of list) {
    const studentName = String(c?.student_name || '').trim() || '未命名學生';
    const studentId = c?.student_id ?? c?.StudentID ?? null;
    const key = studentId != null && studentId !== ''
      ? `sid:${studentId}`
      : `name:${studentName}`;
    if (!groupedMap.has(key)) {
      const group = { key, student_id: studentId, student_name: studentName, school_grade: '', courses: [] };
      groupedMap.set(key, group);
      grouped.push(group);
    }
    const g = groupedMap.get(key);
    if (!g.school_grade) g.school_grade = studentSchoolGradeLabel(c);
    g.courses.push(c);
  }
  return grouped;
};

const groupedCourses = computed(() => groupCoursesByStudent(courses.value));

// Keep disclosure and tab relationships stable without exposing student names
// (which may contain spaces or punctuation) in DOM ids.
const domKey = (key) => String(key ?? '').replace(/[^a-zA-Z0-9_-]/g, '-');
const studentGroupToggleId = (key) => `student-group-toggle-${domKey(key)}`;
const studentGroupPanelId = (key, tab) => `student-group-panel-${tab}-${domKey(key)}`;
const studentGroupTabId = (key, tab) => `student-group-tab-${tab}-${domKey(key)}`;
const historySegmentKey = (key, segmentKey) => `${key}:${segmentKey}`;
const historyGroupPanelId = (key, segmentKey) => `student-history-panel-${domKey(key)}-${domKey(segmentKey)}`;

const resetExpandedStudentGroups = (groups = groupedCourses.value) => {
  expandedStudentGroups.value = new Set(groups.map((g) => g.key));
};

const toggleStudentGroup = (groupKey) => {
  const next = new Set(expandedStudentGroups.value);
  if (next.has(groupKey)) next.delete(groupKey);
  else next.add(groupKey);
  expandedStudentGroups.value = next;
};

const groupHasPausedCourse = (group) =>
  (group?.courses || []).some((c) => c.status === 'inactive' && !effectiveClosedReason(c));

const activeCourses = (group) => (group?.courses || []).filter(c => !isCourseManagementHistory(c));
const historyCourses = (group) => (group?.courses || []).filter(c => isCourseManagementHistory(c));
const courseDisplaySections = (group) => {
  const segments = buildContractChronology(group?.courses || []);
  // #559: one disclosure per student; preserve newest-created order within each collection.
  // Classification and financial actions still use the existing server-owned verdicts.
  return ['working', 'history'].map(kind => ({
    kind, key: kind, courses: segments.filter(segment => segment.kind === kind).flatMap(segment => segment.courses),
  })).filter(section => section.kind === 'working' || section.courses.length > 0);
};
const historyAttentionCount = (courses) => courses.filter(course =>
  course.usage_balance_status === 'review_required' || ['pending', 'review'].includes(closedPaymentState(course)),
).length;

// #2007/#2006: a renewal that left the old course open shows up here as two
// "進行中" rows fighting over the same teacher slot. Paused rows remain in
// this display collection for follow-up, but slotOccupancy excludes them to
// match the backend Stop=0 occupancy contract (in-app #283).
// A student rarely has more than a handful of active courses, so recomputing
// per render is cheap — no memoization needed.
const hasSlotConflict = (group, c) => coursesWithSlotConflicts(activeCourses(group)).has(c.id);

// #2007 phase 2: collapse this row's schedule warnings (slot conflict / drift /
// contract exception / usage-balance review) to one summary chip instead of
// stacking every badge inline — see frontend/src/lib/courseRowWarnings.js.
const rowWarningSummary = (group, c) => courseRowWarningSummary(
  { ...c, hasSlotConflict: hasSlotConflict(group, c) },
  usageBalanceWarningTitle,
);
const expandedHistoryGroups = ref(new Set());
const toggleHistoryGroup = (key) => {
  const s = new Set(expandedHistoryGroups.value);
  if (s.has(key)) s.delete(key);
  else s.add(key);
  expandedHistoryGroups.value = s;
};

const expandAllGroups = () => {
  resetExpandedStudentGroups(groupedCourses.value);
};
const collapseAllGroups = () => {
  expandedStudentGroups.value = new Set();
};

const coursesByType = computed(() => {
  const c = courses.value;
  return {
    one_on_one: c.filter(x => x.class_type === 'one_on_one').length,
    one_on_two: c.filter(x => x.class_type === 'one_on_two').length,
    one_on_three: c.filter(x => x.class_type === 'one_on_three').length,
    tutoring: c.filter(x => x.class_type === 'tutoring').length,
    trial: c.filter(x => x.class_type === 'trial').length
  };
});

const coursesBySubject = computed(() => {
  const map = {};
  for (const c of courses.value) {
    const s = c.subject || '';
    if (!s) continue;
    map[s] = (map[s] || 0) + 1;
  }
  return Object.entries(map).map(([subject, count]) => ({
    subject,
    label: getSubjectLabel(subject),
    count
  })).sort((a, b) => b.count - a.count);
});

const hasActiveCourseFilters = computed(() => (
  Boolean(trustStudentId.value) || ['name', 'class_type', 'teacher_name', 'teacher_id', 'course_status']
    .some((key) => String(filters.value[key] ?? '').trim() !== '')
));
const activeCourseFilterLabels = computed(() => [
  (filters.value.name || trustStudentId.value) && `學生：${filters.value.name || '已指定'}`,
  filters.value.class_type && `類型：${classTypeLabel(filters.value.class_type)}`,
  (filters.value.teacher_name || filters.value.teacher_id) && `老師：${filters.value.teacher_name || '已指定'}`,
  filters.value.course_status && `狀態：${filters.value.course_status === 'active' ? '進行中' : '已暫停'}`,
].filter(Boolean));

function clearCourseFilters() {
  filters.value = { name: '', class_type: '', teacher_name: '', teacher_id: '', course_status: '' };
  trustStudentId.value = 0;
  loadCourses(1);
}

const courseLensMetrics = computed(() => {
  const visibleCourses = courses.value;
  const activeCount = visibleCourses.filter(isActiveCourse).length;
  const attentionCount = visibleCourses.filter((course) => {
    const remaining = displayRemainingSessions(course);
    return isSessionMode(course)
      && remaining != null
      && isLowRemaining(Number(remaining))
      && !effectiveClosedReason(course);
  }).length;
  const usageReviewCount = visibleCourses.filter((course) => course.usage_balance_status === 'review_required').length;
  const pausedCount = visibleCourses.filter((course) => course.status === 'inactive' && !effectiveClosedReason(course)).length;

  return [
    {
      key: 'students',
      label: '本頁學生',
      value: groupedCourses.value.length,
      hint: pagination.value.total ? `篩選結果 ${pagination.value.total} ${pagination.value.byStudent ? '位學生' : '筆課程'}` : '目前沒有篩選結果',
      tone: 'neutral',
    },
    {
      key: 'active',
      label: '進行中',
      value: activeCount,
      hint: '可優先查看排課與堂數',
      tone: 'success',
    },
    {
      key: 'attention',
      label: '續報提醒',
      value: attentionCount,
      hint: attentionCount ? '剩餘 2 堂以下' : '目前沒有低堂數提醒',
      tone: attentionCount ? 'warning' : 'neutral',
    },
    {
      key: 'usage-review',
      label: '堂數待對帳',
      value: usageReviewCount,
      hint: usageReviewCount ? '課堂狀態與扣堂紀錄不一致' : '目前沒有堂數對帳提醒',
      tone: usageReviewCount ? 'danger' : 'neutral',
    },
    {
      key: 'paused',
      label: '暫停中',
      value: pausedCount,
      hint: pausedCount ? '不列入新增排課' : '目前沒有暫停課程',
      tone: pausedCount ? 'info' : 'neutral',
    },
  ];
});

// #4150: label/tone/next action come from the shared coursePaymentBadge; only the CSS class and button text are local.
const paymentBadge = (course) => coursePaymentBadge(course, { monthlyPeriod: true });
const paymentStatusTone = (course) => coursePaymentStatusTone(course, { monthlyPeriod: true });
// A payment chip of at most this many characters stays on one line; a longer one wraps inside the cell.
const PAYMENT_CHIP_NOWRAP_MAX = 8;
// 帳務資料 table: the header stays at the top of the scrolling panel; loading / empty / error lines share one padding.
const BILLING_HEAD = 'tw:sticky tw:top-0 tw:z-[1]';
const BILLING_STATE = 'tw:px-5 tw:py-4 tw:text-tpl-body';
// Under 1024px the table is a list of stacked cards (CSS `max-lg`, see dataTable.stack*): one primary action stays visible, the rest sit in the 更多 menu.
// The period `start ~ end` breaks between its two dates, never inside one (each date is one non-breaking fact).
const billingPeriodParts = (course) => String(formatCoursePeriod(course.first_class_date || course.StartDate, course.end_date || course.EndDate)).split(' ~ ');
const billingPrimaryIsNext = (row, group) => !isEstimateBillingRow(row) && !billingLeadCourse(row, group) && showsBillingRowNextAction(row.course);
const showsBillingRowPaymentNotice = (row, group) => !isEstimateBillingRow(row) && !billingLeadCourse(row, group) && isPaymentNoticeAvailable(row.course);
const billingMenuGroups = (row, group) => {
  const items = [];
  if (showsBillingRowPaymentNotice(row, group)) items.push({ id: 'payment-slip', label: '繳費單' });
  if (billingPrimaryIsNext(row, group)) items.push({ id: 'ledger', label: '在這裡看帳務' });
  return items.length ? [{ id: 'billing', items }] : [];
};
const runBillingMenu = (id, row) => (id === 'payment-slip' ? openPaymentSlip(row.course) : openTuitionLedger(row.course));
// The facts of a history card (開課, 老師, 費用, 堂數, 繳費): two per row on a phone, as many as fit from 768 up.
const HISTORY_FACT_GRID = 'tw:grid tw:grid-cols-2 tw:gap-x-4 tw:gap-y-3 tw:m-0 tw:md:grid-cols-[repeat(auto-fit,minmax(10.5rem,1fr))]';
// 堂數: low = danger, but a paused course's low count is muted, not red (it is not being used).
const remainingValueTone = (course) => {
  if (!(isSessionMode(course) && isLowRemaining(displayRemainingSessions(course)))) return 'tw:text-foreground';
  return courseRowClass(course)['course-paused'] ? 'tw:text-tpl-secondary' : toneText.danger;
};
const currentInvoiceForBillingRow = (row) => {
  const invoices = Array.isArray(row?.invoices) ? row.invoices.filter((invoice) => invoice?.status !== 'void') : [];
  return invoices.find((invoice) => ['unpaid', 'partial'].includes(invoice?.status)) || invoices[0] || null;
};
const isEstimateBillingRow = (row) => {
  const invoice = currentInvoiceForBillingRow(row);
  return row.sharedMonthlyBill?.isEstimate === true || invoice?.status === 'estimate'
    || (!invoice && row.course?.monthly_payment?.payment_status === 'estimate');
};
const paymentStatusButtonLabel = (course) => paymentBadge(course).label;
// Chip text: long billing sentences shorten through the one helper (courseMoneyState); the full sentence stays in title / aria-label.
const paymentStatusChipText = (course) => shortPaymentLabel(paymentStatusButtonLabel(course));
const paymentNextActionLabel = (course) => {
  const nextAction = paymentBadge(course).nextAction;
  if (nextAction === 'none') return '';
  if (nextAction === 'report_payment') return '登記收款';
  if (isDirectorLegacyRow(course)) return '補登收款';
  if (nextAction === 'view_report') return `查看「${REPORT_STATUS_LABELS.pending}」`;
  return '在這裡看帳務';
};
const isTutoringCourse = (course) => course?.class_type === 'tutoring';
const isTutoringBillingAnomaly = (course) => isTutoringCourse(course) && course?.tutoring_billing_anomaly === true;
const shouldShowPaymentAction = (course) => !isTutoringCourse(course);
// #3982: paid / review-needed rows fall back to 在這裡看帳務, which the billing row already shows as its own button.
const showsBillingRowNextAction = (course) => shouldShowPaymentAction(course) && paymentNextActionLabel(course) !== '在這裡看帳務';
const paymentStatusHelpTitle = (course) => {
  if (isTutoringBillingAnomaly(course)) return '輔導課不應產生付款義務；帳務資料需由主任檢查。';
  if (isTutoringCourse(course)) return '無須繳費；輔導課不產生付款義務。';
  if (isLegacyPaidFlagOnly(course)) return LEGACY_FLAG_ACTION_HELP;
  return `${paymentStatusButtonLabel(course)}；付款狀態不可直接操作，請使用「${paymentNextActionLabel(course)}」`;
};
const reportStatusLabel = (status) => REPORT_STATUS_LABELS[status] || status || '—';
// Shared packages (#442) and a confirmed shared monthly bill (#645) each guide covered rows to the course carrying the payment.
const billingLeadCourse = (row, group) => {
  const lead = row.sharedMonthlyBill?.leadCourse || sharedPackageBillingLead(row.course, studentBillingState.value[group.key]?.rows || []);
  return lead && lead.id !== row.course.id && !isTutoringCourse(row.course) ? lead : null;
};
const hasMixedPackagePaymentStatuses = (key) => {
  const rows = studentBillingState.value[key]?.rows || [];
  const packageStatuses = rows
    .filter(({ course }) => isPackageMember(course))
    .map(({ course }) => paymentStatusButtonLabel(course));
  return packageStatuses.length > 1 && new Set(packageStatuses).size > 1;
};

const formatMoney = (value) => {
  const n = Number(value ?? 0);
  return Number.isFinite(n) ? n.toLocaleString() : '0';
};

// Resolves { ok: true } when this request won, undefined when superseded, and { ok: false, error } when both
// list sources fail (shows the refresh-failure hint; rows are kept only for the same query, listKey).
let courseListBranchId = null; // campus whose rows courses.value holds
let courseReportIds = null; // Original IDs before Number() coercion, bound to the winning list's rows.
let courseListSource = null; // 'primary' | 'fallback': which source fed courses.value (in-app #540 report snapshot)
let quietRefreshNext = false; // set by the re-activation refetch: no loading flag, rows stay on screen
const restoreCancelledUnit = ref(null);
const canRestoreCancelled = (u) => isDirectorRole(props.userRole) && !!u?.id && isVisibleCancelledSession(u);
const openRestoreCancelled = (u) => { restoreCancelledUnit.value = u; };
const onCancelledRestored = async () => {
  restoreCancelledUnit.value = null;
  await reloadCoursesQuietly();
};
const reloadCoursesQuietly = () => { quietRefreshNext = true; return loadCourses(pagination.value.page); };
// in-app #610: an ended contract that still owes can be waived right here (same dialog and request as 帳務中心).
// Package members are waived as a whole in 帳務中心; the server still decides (WaiveGate) and its refusal shows in the dialog.
const waiveTarget = ref(null);
const canWaiveClosed = (c) => isDirectorRole(props.userRole) && canWaiveClosedCourse(c);
const openWaive = (c, group) => { waiveTarget.value = { id: c.id, student_name: c.student_name || group?.student_name || '', subject: getSubjectLabel(c.subject) }; };
function onCourseWaived() {
  waiveTarget.value = null;
  toastRef.value?.show?.({ title: `已改成「${WAIVED_LABEL}」`, variant: 'success' });
  reloadCoursesQuietly();
}
const loadCourses = async (page = 1) => {
  const requestId = ++courseLoadRequestId;
  closedCourseNotice.value = null;
  restoreAfterSharedReview = false; // A new list request supersedes the pending restoration.
  courseNavigationError.value = '';
  courseReportIds = null; // A quiet refresh also invalidates the old selection.
  const quiet = quietRefreshNext;
  quietRefreshNext = false;
  if (!props.branchId) {
    if (isCurrentListRequest(requestId, courseLoadRequestId)) coursesLoading.value = false;
    courses.value = [];
    pagination.value = { page: 1, lastPage: 1, total: 0, perPage: 50 };
    completedSessionDatesByCourse.value = {};
    sessionsByCourse.value = {};
    expandedStudentGroups.value = new Set();
    courseListOutcome.cleared();
    return;
  }
  if (!quiet) coursesLoading.value = true;
  // Cleared only once this request wins, so a failed/superseded load keeps them (Codex r4289665973).
  const sessionCaches = [completedSessionDatesByCourse, sessionsByCourse];
  const selectedTrustStudentId = trustStudentId.value;
  const listKey = JSON.stringify([props.branchId, page, filters.value, selectedTrustStudentId, pendingConvertTrialId.value, pendingManualSessionId.value, pendingLessonsCourseId.value, convertTrialStudentId.value]);
  try {
    const { data: { session: sess } } = await supabase.auth.getSession();
    let token = sess?.access_token;
    if (!token) {
      try {
        token = JSON.parse(localStorage.getItem('alltrue_session') || '{}')?.access_token || '';
      } catch { token = ''; }
    }
    loadPendingLeaveWorkflows(token);
    if (token) {
      const params = new URLSearchParams({
        branch_id: String(props.branchId),
        page_by: 'student',
        per_page: String(pagination.value.perPage),
        page: String(page),
      });
      // A manual-session handoff fetches that student's courses only, so list filters can't hide the target (#382).
      const pinnedHandoff = Boolean(pendingManualSessionId.value || pendingLessonsCourseId.value);
      if (!pinnedHandoff && filters.value.class_type) params.set('class_type', filters.value.class_type);
      if (!pinnedHandoff && filters.value.teacher_id) params.set('teacher_id', String(filters.value.teacher_id));
      if (!pinnedHandoff && filters.value.teacher_name?.trim()) params.set('teacher_name', filters.value.teacher_name.trim());
      if (!pinnedHandoff && filters.value.course_status) params.set('status', filters.value.course_status);
      if (!pinnedHandoff && !selectedTrustStudentId && filters.value.name) params.set('name', filters.value.name);
      if (selectedTrustStudentId) params.set('student_id', String(selectedTrustStudentId));
      // convert-trial deep link: pin the target student so same-name/pagination can't hide the course.
      if ((pendingConvertTrialId.value || pendingManualSessionId.value || pendingLessonsCourseId.value) && convertTrialStudentId.value) params.set('student_id', String(convertTrialStudentId.value));
      if (pendingLessonsCourseId.value) {
        // Ownership comes from the student campus; a missing/legacy classroom is not the lookup boundary.
        params.delete('branch_id');
        params.set('campus_id', String(props.branchId));
        params.set('course_id', String(pendingLessonsCourseId.value));
      }
      const res = await authedFetch(`/api/v1/student-classes?${params}`, {
        credentials: 'include',
        headers: { 'Accept': 'application/json' }
      }, token);
      if (res.ok) {
        const json = await res.json();
        const list = json?.data ?? json;
        const arr = Array.isArray(list) ? list : (list?.data ?? []);
        const result = arr.map(c => ({
          ...c,
          id: Number(c?.id ?? c?.ID ?? 0),
          data_source: 'laravel',
          student_name: c.student_name ?? '—',
          teacher_name: c.teacher_name ?? '',
          memo: c.memo ?? c.Memo ?? '',
          sessions_used: c.sessions_used ?? c.UsedSessions ?? null,
          remaining_sessions: c.remaining_sessions ?? c.RemainingSessions ?? null
        }));
        if (!isCurrentListRequest(requestId, courseLoadRequestId)) return;
        pagination.value = {
          page: Number(json?.current_page ?? page),
          lastPage: Number(json?.last_page ?? 1),
          total: Number(json?.total ?? arr.length),
          byStudent: json?.page_by === 'student',
          perPage: pagination.value.perPage,
        };
        courseListSource = 'primary';
        courseListBranchId = props.branchId;
        courses.value = result;
        courseListOutcome.succeeded(listKey);
        clearRowCachesForWinningRequest(requestId, courseLoadRequestId, sessionCaches);
        if (courseManagerEnabled) {
          courseReportIds = new WeakMap(courses.value.map((row, i) => [row, arr[i]?.id ?? arr[i]?.ID]));
        }
        resetExpandedStudentGroups(groupCoursesByStudent(result));
        syncCourseManagerCourseFromList();
        sessionDataLoadFailed.value = false;
        const isCurrent = () => isCurrentListRequest(requestId, courseLoadRequestId);
        const sessionsOk = await loadClassSessionsForCourses(result, token, isCurrent);
        if (!isCurrent()) return;
        if (sessionsOk === false) sessionDataLoadFailed.value = true;
        const effectiveSessionsOk = await loadEffectiveSessionDates(result, token, isCurrent);
        if (!isCurrent()) return;
        if (effectiveSessionsOk === false) sessionDataLoadFailed.value = true;
        coursesLoading.value = false;
        return { ok: true };
      }
    }
  } catch (_) {}
  let query = supabase
    .from('student-classes')
    .select('*, student:students(name, remaining_lessons), teacher:profiles(username)')
    .eq('branch_id', props.branchId);

  if (filters.value.class_type) query = query.eq('class_type', filters.value.class_type);
  if (filters.value.teacher_id) query = query.eq('teacher_id', Number(filters.value.teacher_id));
  if (selectedTrustStudentId) query = query.eq('student_id', selectedTrustStudentId);
  const { data, error: fallbackError } = await query;
  const fallbackRows = fallbackListRows({ data, error: fallbackError });
  if (fallbackRows === null) {
    if (!isCurrentListRequest(requestId, courseLoadRequestId)) return;
    // Rows from another query (branch, filter, page) are cleared as on base, never kept (Codex r4289977924).
    if (!courseListOutcome.failed(listKey)) {
      courses.value = [];
      pagination.value = { page: 1, lastPage: 1, total: 0, perPage: pagination.value.perPage };
      clearRowCachesForWinningRequest(requestId, courseLoadRequestId, sessionCaches);
      resetExpandedStudentGroups([]);
    }
    coursesLoading.value = false;
    return { ok: false, error: fallbackError || new Error('course list unavailable') };
  }
  let result = fallbackRows.map(c => ({
    ...c,
    id: Number(c?.id ?? c?.ID ?? 0),
    data_source: 'supabase',
    _noncanonical: true,
    student_name: c.student?.name || '—',
    teacher_name: c.teacher_name || c.teacher?.username || '',
    memo: c.memo ?? c.Memo ?? '',
    sessions_used: c.sessions_used ?? c.used_sessions ?? c.UsedSessions ?? null,
    remaining_sessions: c.remaining_sessions ?? c.RemainingSessions ?? null,
    branch_name: null,
    room_name: null,
    settlement_day: null
  }));

  if (filters.value.teacher_id) {
    const id = String(filters.value.teacher_id);
    result = result.filter(c => String(c.teacher_id ?? c.TeacherID ?? '') === id);
  }
  if (!selectedTrustStudentId && filters.value.name) {
    const q = filters.value.name.toLowerCase();
    const courseNumber = courseNumberFromSearch(filters.value.name); // 「課程 004635」 typed in the search box
    result = result.filter(c => c.student_name.toLowerCase().includes(q) || (courseNumber !== null && Number(c.id) === courseNumber));
  }
  if (filters.value.teacher_name?.trim()) {
    const q = filters.value.teacher_name.trim().toLowerCase();
    result = result.filter(c => (c.teacher_name || '').toLowerCase().includes(q));
  }

  if (!isCurrentListRequest(requestId, courseLoadRequestId)) return;
  pagination.value = { page: 1, lastPage: 1, total: result.length, perPage: pagination.value.perPage };
  courseListSource = 'fallback';
  courseListBranchId = props.branchId;
  courses.value = result;
  courseListOutcome.succeeded(listKey);
  clearRowCachesForWinningRequest(requestId, courseLoadRequestId, sessionCaches);
  resetExpandedStudentGroups(groupCoursesByStudent(result));
  const isCurrent = () => isCurrentListRequest(requestId, courseLoadRequestId);
  try {
    const token = await getAccessToken();
    sessionDataLoadFailed.value = false;
    const sessionsOk = await loadClassSessionsForCourses(result, token || '', isCurrent);
    if (!isCurrent()) return;
    if (sessionsOk === false) sessionDataLoadFailed.value = true;
    const effectiveSessionsOk = await loadEffectiveSessionDates(result, token || '', isCurrent);
    if (!isCurrent()) return;
    if (effectiveSessionsOk === false) sessionDataLoadFailed.value = true;
  } catch (_) {
    if (!isCurrentListRequest(requestId, courseLoadRequestId)) return;
    sessionsByCourse.value = {};
    sessionDataLoadFailed.value = true;
  }
  if (!isCurrentListRequest(requestId, courseLoadRequestId)) return;
  coursesLoading.value = false;
  return { ok: true };
};

const {
  showRescheduleModal, rescheduleCourse, rescheduleForm, rescheduleSessionOptions,
  rescheduleSubmitting, rescheduleError,
  openReschedule, onRescheduleNewStartChange, submitReschedule,
  showMakeupSlotsModal, makeupLoading, makeupDateRange, availableMakeupSlots,
  makeupSlotsGrouped, fetchMakeupSlots, selectMakeupSlot,
  pendingMakeupsByCourse, fetchPendingMakeups, cancelMakeupSchedule,
} = useRescheduleAndMakeup({
  supabase,
  branchId: computed(() => props.branchId),
  computeEndTime,
  normalizeTo30Min,
  dayOfWeekFromDate,
  classSessionsByCourse,
  sessions,
  ensureCompletedSessionDatesLoaded,
  loadCourses,
  getCapacityForClassType,
});

function toggleDatesAndMakeups(c) {
  const wasExpanded = expandedDates.value.has(c.id);
  const pendingDates = toggleDates(c);
  if (!wasExpanded) fetchPendingMakeups(c).catch(() => {});
  return pendingDates;
}

function formatMakeupDate(ms) {
  const days = ['日', '一', '二', '三', '四', '五', '六'];
  const d = new Date(ms.schedule_date + 'T00:00:00');
  const mm = String(d.getMonth() + 1).padStart(2, '0');
  const dd = String(d.getDate()).padStart(2, '0');
  const dow = days[d.getDay()] ?? '';
  const start = (ms.start_time || '').slice(0, 5);
  const end = (ms.end_time || '').slice(0, 5);
  return `${mm}/${dd}（${dow}）${start}${end ? '–' + end : ''}`;
}


const {
  showSessionEditModal, sessionEditMode, sessionEditSubmitting, sessionEditForm,
  secondaryStatusSelection, secondaryStatusOptions,
  SESSION_STATUS_TRANSITIONS, SESSION_STATUS_LABELS,
  sessionStatusLabel, canTransitionTo, applySecondaryStatus,
  openSessionEdit, openSessionEditFromAction, closeSessionEdit,
  doStatusChange,
  startRetroLeave, doRetroLeave,
  startSessionReschedule, fetchMakeupSlotsForEdit, doSessionReschedule,
  startSubstitute, doSubstitute,
  startEditNoteTime, doEditNoteTime,
  chipActionDialog, closeChipActionDialog, confirmChipActionDialog,
} = useSessionEditFlow({
  unifiedLessonChange: FEATURE_SUBSTITUTE_V2,
  reviewExisting: (...args) => reviewExisting(...args),
  supabase,
  branchId: computed(() => props.branchId),
  dayOfWeekFromDate,
  getSessionDisplayRow,
  getSessionRowsForDate,
  reloadCourseSessions,
  formatAttendanceTooltipTime,
  updateLocalSessionRow,
  ensureCompletedSessionDatesLoaded,
  displaySessions,
  todayYmd,
  rescheduleCourse,
  rescheduleForm,
  fetchMakeupSlots,
  notify: (options) => toastRef.value?.show(options),
  loadCourses,
  openQuickAddSessionModal,
});

// ===== PRD 9c058f19 代課 V2（與 SmartCalendar 對齊：卡片式 Picker + ToastWithUndo） =====
const featureSubstituteV2 = FEATURE_SUBSTITUTE_V2;
const showSubstituteV2Modal = ref(false);
const substituteV2PickerRef = ref(null);
const toastRef = ref(null);
const substituteV2SessionId = ref(null);
const substituteV2Context = ref({});

// 多數使用者為單分校主任，名稱由後端返回時可擴充；此處使用 id → label 降級，保持 UX 可用。
const branchNameMap = computed(() => {
  const m = {};
  const bid = Number(props.branchId || 0);
  if (bid > 0) m[bid] = `分校#${bid}`;
  return m;
});

// Picker 期望 { id, name, branch_ids }；本頁 teachers 欄位是 username，需映射補上 name。
const teachersForPicker = computed(() =>
  (teachers.value || []).map((t) => ({
    id: t.id,
    name: t.name || t.username || `老師#${t.id}`,
    username: t.username || '',
    branch_ids: Array.isArray(t.branch_ids) ? t.branch_ids : [],
  }))
);

// 從「單堂檢視」觸發 V2 代課選擇器：以 sessionEditForm 內容建構 context。
const openSubstituteV2FromEdit = () => {
  const form = sessionEditForm.value || {};
  const course = form.course || {};
  if (!form.session_id) {
    alert('找不到該堂次 ClassSession，無法設定代課。');
    return;
  }
  substituteV2SessionId.value = form.session_id;
  // in-app #205 / #203 family: student_id drives exclude_student_id on availability
  // so the candidate is not blocked by this student's own scheduled occupancy.
  const studentId = Number(
    form.student_id ?? course.student_id ?? course.StudentID ?? 0
  ) || null;
  substituteV2Context.value = {
    student_id: studentId,
    student_name: form.student_name || course.student_name || '',
    subject_id: course.subject_id || null,
    subject_label: getSubjectLabel(form.subject || course.subject) || '',
    class_type: form.class_type || course.class_type || '',
    session_date: form.session_date || '',
    start_time: (form.start_time || '').toString().slice(0, 5),
    end_time: (form.end_time || '').toString().slice(0, 5),
    current_teacher_id: form.teacher_id ?? null,
    current_teacher_name: form.teacher_name || '',
    original_teacher_id: course.teacher_id ?? null,
    original_teacher_name: course.teacher_name || '',
    substitute_notice: form.substitute_notice === true,
    session_campus_id: Number(props.branchId || 0) || null,
  };
  closeSessionEdit();
  showSubstituteV2Modal.value = true;
};

const reviewExisting = useExistingLessonReview(() => [
  props.branchId, props.userRole, showSessionEditModal.value, sessionEditMode.value, sessionEditForm.value,
  sessionEditForm.value?.session_id, sessionEditForm.value?.student_id, sessionEditForm.value?.substitute_teacher_id,
  showSubstituteV2Modal.value, substituteV2Context.value, substituteV2SessionId.value,
], (nav) => emit('navigate', nav));

const onSubstituteV2Submit = async (submitPayload, ticket = null) => {
  const { substitute_teacher_id, reason, new_date, new_start_time, new_end_time } = submitPayload || {};
  const sessionId = ticket?.sessionId ?? substituteV2SessionId.value;
  const review = reviewExisting((ticket?.context ?? substituteV2Context.value).student_id, sessionId);
  try {
    const token = await getAccessToken();
    if (ticket && !ticket.owns()) return;
    if (!token && ticket) return ticket.fail('請重新登入');
    if (!token) {
      substituteV2PickerRef.value?.setError?.('請重新登入');
      return;
    }
    const body = {
      substitute_teacher_id: Number(substitute_teacher_id),
      reason: reason || null,
    };
    // PRD f0cce4d5：合併代課+換時（三欄同填同省）
    if (new_date && new_start_time && new_end_time) {
      body.new_date = new_date;
      body.new_start_time = new_start_time;
      body.new_end_time = new_end_time;
    }
    const res = await authedFetch(`/api/v1/class-sessions/${sessionId}/substitute`, {
      method: 'POST', credentials: 'include',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify(body),
    }, token);
    const json = await res.json().catch(() => ({}));
    if (ticket && !ticket.owns()) return;
    if (!res.ok) {
      if (await review(res.status, json, () => { if (ticket) ticket.complete(); else showSubstituteV2Modal.value = false; })) return;
      if (ticket) return (res.status >= 500 || res.status === 408) ? ticket.accept(null) : ticket.fail(json.message || '請檢查時段和老師');
      const msg = json.message || res.statusText || '代課設定失敗';
      substituteV2PickerRef.value?.setError?.(msg);
      return;
    }
    if (ticket && !ticket.accept(json)) return;
    showSubstituteV2Modal.value = false;

    // 對齊 SmartCalendar：先在本地 patch 這堂的授課老師，再整體重載
    const ctx = ticket?.context || substituteV2Context.value || {};
    const courseKey = sessionEditForm.value?.student_class_id || sessionEditForm.value?.course?.id;
    ticket?.complete();
    const teacherName =
      json.substitute_teacher_name ||
      (teachers.value || []).find((t) => Number(t.id) === Number(substitute_teacher_id))?.username ||
      `#${substitute_teacher_id}`;
    const uiSeconds = Number(json.undo_window_seconds);
    const durationMs = Number.isFinite(uiSeconds) && uiSeconds > 0 ? uiSeconds * 1000 : 5000;
    const isCombined = json.rescheduled === true || json.operation_type === 'substitute_with_reschedule';
    const effDate = json.session_date || ctx.session_date;
    const effStart = json.start_time || ctx.start_time;
    const effEnd = json.end_time || ctx.end_time;
    const origDate = json.original_session_date || ctx.session_date;
    const origStart = json.original_start_time || ctx.start_time;
    const origEnd = json.original_end_time || ctx.end_time;
    // PRD f0cce4d5 P2：不等整頁重載，立即在本地 patch 代課老師 + （若換時）新日期/新時段
    if (json.substitute_teacher_id) {
      const teacherObj = (teachers.value || []).find((t) => Number(t.id) === Number(json.substitute_teacher_id));
      const patch = sessionViewModelPatchFromApi({
        id: sessionId,
        teacher_id: json.substitute_teacher_id,
        teacher_name: json.substitute_teacher_name || teacherObj?.username || '',
        session_date: isCombined ? effDate : undefined,
        start_time: isCombined ? effStart : undefined,
        end_time: isCombined ? effEnd : undefined,
      });
      if (patch) updateLocalSessionRow(courseKey, patch);
    }

    if (json.restored_teacher_id != null || json.subject_moved === true) {
      // #3780: a restore is not a new substitute -- confirm it, no substitute-undo (it would 409).
      // #6530: neither is a shared-pool lesson that became the other subject's own lesson.
      toastRef.value?.show?.({ title: json.message || '已回復正班老師', description: ctx.student_name || '', variant: 'success', durationMs: 5000 });
      await loadCourses();
      return;
    }
    const description = isCombined
      ? `${ctx.student_name ? ctx.student_name + ' · ' : ''}已調整至 ${effDate} ${effStart}~${effEnd}`
      : (ctx.student_name ? `${ctx.student_name} · ${ctx.session_date} ${ctx.start_time}` : '');
    toastRef.value?.show?.({
      title: isCombined ? `已指派 ${teacherName} 代課並調整時間` : `已指派 ${teacherName} 代課`,
      description,
      variant: 'success',
      durationMs,
      undoDescription: isCombined ? '代課與換時已撤銷，家長通知已作廢' : '代課已撤銷，家長通知已作廢',
      onUndo: substitutionUndo(sessionId, json.substitution_revision, async (receipt) => {
        // PRD f0cce4d5 P2：Undo 也先就地還原本地 row（老師 + 若含換時則還原時間），不等重載
        const undoPatch = sessionViewModelPatchFromApi({
          id: sessionId,
          teacher_id: receipt.restored_teacher_id || ctx.original_teacher_id,
          teacher_name: ctx.original_teacher_name,
          session_date: isCombined ? receipt.restored_session_date || origDate : undefined,
          start_time: isCombined ? receipt.restored_start_time || origStart : undefined,
          end_time: isCombined ? receipt.restored_end_time || origEnd : undefined,
        });
        if (undoPatch) updateLocalSessionRow(courseKey, undoPatch);
        await loadCourses();
      }),
    });
    await loadCourses();
  } catch (e) {
    if (ticket) return ticket.accept(null);
    substituteV2PickerRef.value?.setError?.(e?.message || '代課設定失敗');
    // Expected validation/business rejection should stay in form state, not global error channel.
    console.warn('[CourseManagement] substitute submit failed', e);
  }
};

const changingLesson = computed(() => featureSubstituteV2 && showSessionEditModal.value && sessionEditMode.value === 'reschedule');
const lessonEdit = useLessonChange({
  form: sessionEditForm, open: changingLesson, teachers, branchId: computed(() => props.branchId),
  fetchBatch: fetchTeachersAvailability, submitTeacher: onSubstituteV2Submit,
  submitTime: doSessionReschedule, close: closeSessionEdit,
});

const loadStudents = async () => {
  const branchId = props.branchId != null ? String(props.branchId) : '';
  if (!branchId) {
    allStudents.value = [];
    return;
  }
  try {
    const token = await getAccessToken();
    if (token) {
      // Every page: the 新增課程 scheduler searches only these options, so a campus over 500 students needs them all.
      const { data: arr } = await fetchAllPages(`/api/v1/students?branch_id=${encodeURIComponent(branchId)}`, token, {
        perPage: 500,
        fetcher: (url, init) => authedFetch(url, { ...init, credentials: 'include' }, token),
      });
      allStudents.value = arr.map((s) => ({
        id: Number(s?.id ?? 0),
        name: String(s?.name ?? '').trim(),
      })).filter((s) => s.id > 0 && s.name);
      return;
    }
  } catch (_) {
    // fallback below
  }

  // Legacy fallback for older local data sources.
  const { data } = await supabase.from('students').select('id, name').eq('branch_id', props.branchId).order('name');
  allStudents.value = data || [];
};

const loadTeachers = async () => {
  const currentBranchId = props.branchId != null ? String(props.branchId) : '';
  if (!currentBranchId) {
    teachers.value = [];
    return;
  }
  try {
    const token = await getAccessToken();
    if (!token) { teachers.value = []; return; }
    const params = new URLSearchParams({
      per_page: 'all',
      branch_id: currentBranchId,
    });
    const res = await authedFetch(`/api/v1/teachers?${params.toString()}`, {
      headers: { 'Accept': 'application/json' }
    }, token);
    const data = await res.json().catch(() => ({}));
    const list = Array.isArray(data) ? data : (data?.data ?? []);
    const filteredRows = (Array.isArray(list) ? list : []).filter((teacher) => {
      if (!isAssignableTeacher(teacher)) return false;
      const branchIds = Array.isArray(teacher?.branch_ids)
        ? teacher.branch_ids.map((id) => String(id))
        : [];
      if (branchIds.length > 0) return branchIds.includes(currentBranchId);
      if (teacher?.branch_id == null) return false;
      return String(teacher.branch_id) === currentBranchId;
    });
    const dedupById = new Map();
    filteredRows.forEach((teacher) => dedupById.set(String(teacher.id), teacher));
    teachers.value = Array.from(dedupById.values()).map((t) => ({
      id: t.id,
      username: t.username,
      branch_ids: Array.isArray(t.branch_ids) ? t.branch_ids : [],
    }));

    if (shouldClearTeacherSelection(backfillForm.value.teacher_id, teachers.value)) {
      backfillForm.value.teacher_id = '';
    }
    if (!editForm.value?.teaching_campus_id && shouldClearTeacherSelection(editForm.value?.teacher_id, teachers.value, { isEditing: showEditModal.value })) {
      editForm.value.teacher_id = '';
    }
  } catch (_) {
    teachers.value = [];
  }
};

let _debouncedTimer = null;
const debouncedLoad = () => {
  clearTimeout(_debouncedTimer);
  _debouncedTimer = setTimeout(() => loadCourses(1), 300);
};
const onStudentSearch = () => {
  trustStudentId.value = 0;
  debouncedLoad();
};
const goToPage = (p) => {
  if (p < 1 || p > pagination.value.lastPage) return;
  loadCourses(p);
};

const loadRoomsForBranch = async () => {
  if (!props.branchId) { rooms.value = []; return; }
  try {
    const token = await getAccessToken();
    const headers = { 'Accept': 'application/json' };
    if (token) headers['Authorization'] = `Bearer ${token}`;
    const res = await trackedFetch(`/api/v1/rooms?branch_id=${props.branchId}&shared=1`, { credentials: 'include', headers });
    if (res.ok) {
      const data = await res.json();
      rooms.value = Array.isArray(data) ? data : [];
    } else rooms.value = [];
  } catch (_) { rooms.value = []; }
};

/** 固定排課／開課日／預設時長是否變更（不含老師費率等非排程欄位） */
function scheduleFingerprintForEdit(form) {
  const f = form || {};
  const days = [...new Set((f.days_of_week || []).map(Number).filter((d) => d >= 1 && d <= 7))]
    .sort((a, b) => a - b)
    .join(',');
  const slotRows = (f.day_time_slots || [])
    .map((s) => ({
      day: Number(s?.day || 0),
      start: normalizeTo30Min(String(s?.start_time || f.start_time || '16:00').slice(0, 5)),
      dur: Math.round((Number(s?.duration_hours || 0) || Number(f.duration_hours) || 2) * 10) / 10,
    }))
    .filter((s) => s.day >= 1 && s.day <= 7)
    .sort((a, b) => a.day - b.day || a.start.localeCompare(b.start) || a.dur - b.dur);
  const slots = slotRows.map((s) => `${s.day}|${s.start}|${s.dur}`).join(';');
  const dur = Math.round((Number(f.duration_hours) || 2) * 10) / 10;
  const start = normalizeTo30Min(String(f.start_time || '16:00').slice(0, 5));
  const first = String(f.first_class_date || '').slice(0, 10);
  const end = String(f.end_date || '').slice(0, 10);
  const mode = String(f.payment_type || 'session');
  return `${days}|${slots}|${dur}|${start}|${first}|${end}|${mode}`;
}

const editCourse = (c, options = {}) => {
  editingId.value = c.id;
  editSaveError.value = null;
  editability.value = null;
  editabilityError.value = '';
  editingCourseRaw.value = c;
  editingCourseFromLaravel.value = isLaravelCourse(c);
  editScheduleOnly.value = options.scheduleOnly === true && editingCourseFromLaravel.value;
  const existingDaysRaw = Array.isArray(c.days_of_week) && c.days_of_week.length
    ? c.days_of_week.map(Number).filter((d) => d >= 1 && d <= 7)
    : (c.day_of_week ? [Number(c.day_of_week)] : []);

  const existingSlots = Array.isArray(c.day_time_slots)
    ? c.day_time_slots
        .map((slot) => ({
          day: Number(slot?.day || 0),
          start_time: normalizeTo30Min(slot?.start_time || c.start_time || '16:00'),
          duration_hours: Number(slot?.duration_hours || 0) || c.duration_hours || 2,
        }))
        .filter((slot) => slot.day >= 1 && slot.day <= 7)
    : [];

  const slotDays = existingSlots.map((s) => s.day).filter((d) => d >= 1 && d <= 7);
  const existingDays = [...new Set([...existingDaysRaw, ...slotDays])].sort((a, b) => a - b);

  editForm.value = {
    student_id: c.student_id ?? c.StudentID ?? '',
    subject: c.subject,
    teacher_id: c.teacher_id || '',
    class_type: c.class_type,
    trial_target_class_type: c.trial_target_class_type ?? null,
    rate_per_30min: c.rate_per_30min,
    rate_unit: c.rate_unit || 'session',
    duration_hours: c.duration_hours ?? 2,
    sessions_purchased: c.sessions_purchased ?? 8,
    remaining_sessions: c.remaining_sessions ?? 0,
    days_of_week: existingDays,
    day_time_slots: existingSlots,
    original_teacher_id: c.teacher_id || '',
    start_time: normalizeTo30Min(c.start_time || '16:00'),
    end_time: c.end_time || '',
    payment_type: c.payment_type || 'session',
    settlement_day: c.settlement_day ?? null,
    monthly_sessions: c.monthly_sessions ?? null,
    first_class_date: c.first_class_date || '',
    end_date: c.end_date || (c.EndDate ? String(c.EndDate).slice(0, 10) : ''),
    scheduling_policy: c.scheduling_policy || 'auto_recurrence',
    teaching_campus_id: c.teaching_campus_id ? Number(c.teaching_campus_id) : null,
    original_teaching_campus_id: c.teaching_campus_id ? Number(c.teaching_campus_id) : null,
    room_id: c.room_id ?? null,
    memo: c.memo ?? c.Memo ?? '',
    paid_at: c.paid_at || c.last_paid_at || '',
    original_paid_at: c.paid_at || c.last_paid_at || ''
  };
  originalFirstClassDate.value = c.first_class_date || '';
  editFormSnapshot.value = JSON.stringify(editForm.value);
  loadRoomsForBranch();
  void loadPartnerCampuses();
  const openModal = options.openModal !== false;
  showEditModal.value = openModal && !courseManagerOpen.value;
  if (showEditModal.value) editDialogHandedOff = false;
  if (editingCourseFromLaravel.value) void loadCourseEditability(c.id);
  nextTick(() => {
    editScheduleBaseline.value = scheduleFingerprintForEdit(editForm.value);
    if (editScheduleOnly.value) document.querySelector('.course-form-wrapper select[aria-label="第1天星期"]')?.focus();
  });
};

const courseEditSaving = ref(false);
const submitEdit = async () => {
  if (courseEditSaving.value || partnerEditLoading.value || editFormRef.value?.hasErrors || editabilityLoading.value) return;
  courseEditSaving.value = true;
  try {
    await persistEdit();
  } finally {
    courseEditSaving.value = false;
  }
};
const persistEdit = async () => {
  const id = editingId.value;
  const submittedForm = editForm.value;
  const form = JSON.parse(JSON.stringify(submittedForm));
  const submittedCourse = editingCourseRaw.value;
  const branchId = props.branchId;
  const current = () => editForm.value === submittedForm && props.branchId === branchId;
  const baseline = editScheduleBaseline.value;
  const scheduleOnly = editScheduleOnly.value;
  const originalSnapshot = editFormSnapshot.value;
  editSaveError.value = null;
  if (editingCourseFromLaravel.value) {
    try {
      const token = await getAccessToken();
      if (token) {
        const endTime = computeEndTime(form.start_time, form.duration_hours);
        const isPackageCourse = isPackageMember(submittedCourse);
        // A memo/payment/teacher edit must not be interpreted as a schedule
        // edit. Sending the schedule fields on every save caused the backend
        // to reconcile or rebuild future projected sessions even when the
        // director only added a note (#231).
        const scheduleChanged = baseline != null && scheduleFingerprintForEdit(form) !== baseline;
        const scheduleFields = scheduleChanged ? {
          duration_hours: form.duration_hours,
          days_of_week: (form.days_of_week || []).length ? form.days_of_week : [],
          start_time: form.start_time,
          day_time_slots: (form.day_time_slots || [])
            .map((slot) => ({
              day: Number(slot?.day || 0),
              start_time: normalizeTo30Min(slot?.start_time || form.start_time || '16:00'),
              duration_minutes: Number(slot?.duration_hours || 0) > 0 ? Math.round(Number(slot.duration_hours) * 60) : undefined,
            }))
            .filter((slot) => slot.day >= 1 && slot.day <= 7),
          end_time: endTime,
          first_class_date: form.first_class_date || null,
          // Count-mode CourseEditForm hides the end_date input; omit end_date so saving other fields never wipes EndDate (#6627).
          ...(form.payment_type === 'monthly' ? { end_date: form.end_date || null } : {}),
          force_rebuild_if_mismatch: true,
        } : {};
        // A paid time-only edit never resubmits pricing or entitlement fields to their writers.
        const body = scheduleOnly
          ? Object.fromEntries(['days_of_week', 'start_time', 'day_time_slots', 'end_time', 'force_rebuild_if_mismatch']
            .filter((key) => Object.hasOwn(scheduleFields, key)).map((key) => [key, scheduleFields[key]]))
          : {
          subject: form.subject,
          teacher_id: form.teacher_id || null,
          // Past sessions keep the former teacher; default effective date = today.
          ...(String(form.original_teacher_id || '') !== String(form.teacher_id || '') && form.teacher_id
            ? { teacher_effective_date: form.teacher_effective_date || ymdInTaipei() }
            : {}),
          class_type: form.class_type,
          ...trialTargetPayload(form),
          rate_per_30min: form.rate_per_30min,
          rate_unit: form.rate_unit || 'session',
          sessions_purchased: form.sessions_purchased,
          ...(isPackageCourse ? {} : { remaining_sessions: form.remaining_sessions }),
          payment_type: form.payment_type,
          scheduling_policy: form.scheduling_policy || 'auto_recurrence',
          settlement_day: form.payment_type === 'monthly' ? form.settlement_day : null,
          monthly_sessions: form.payment_type === 'monthly' ? form.monthly_sessions : null,
          ...(String(form.teaching_campus_id ?? '') !== String(form.original_teaching_campus_id ?? '')
            ? { teaching_campus_id: form.teaching_campus_id || null }
            : {}),
          room_id: form.room_id || null,
          Memo: form.memo || null,
          ...scheduleFields,
        };
        if (!scheduleOnly && String(form.paid_at || '') !== String(form.original_paid_at || '')) {
          body.paid_at = form.paid_at ? form.paid_at : null;
        }
        const res = await authedFetch(`/api/v1/student-classes/${id}`, {
          method: 'PUT',
          credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(body)
        }, token);
        if (res.ok) {
          const payload = await res.json().catch(() => ({}));
          if (!current()) return;
          const sync = payload?.session_sync || {};
          editScheduleBaseline.value = null;
          let successMsg = '課程已更新。';
          if (scheduleChanged) {
            const u = Number(sync.updated_future_sessions ?? 0);
            if (u > 0) {
              successMsg += ` 已依新固定排課同步 ${u} 筆未上堂次（已點名／已核准堂次維持不變）。`;
            } else {
              successMsg += ' 未上預排堂次已與新固定排課對齊（無需變更或已無未上堂次）。';
            }
          }
          if (sync?.rebuilt) {
            successMsg += ` 已依新開課日重排 ${Number(sync.created_sessions || 0)} 堂。`;
            if (sync?.reason === 'start_date_aligned') {
              successMsg += '（堂次首日已與開課日重新對齊）';
            }
          } else if (sync?.reason === 'partial_rebuild') {
            // 有歷史記錄但開課日改變：已鎖定堂次保留，未來未鎖定堂次重排
            const updated = Number(sync.updated_future_sessions || 0);
            if (updated > 0) {
              successMsg += ` 已鎖定已點名／已核准堂次，並將 ${updated} 筆未來未上堂次依新開課日重新排程。`;
            } else {
              successMsg += ' 已鎖定已點名／已核准堂次；未來堂次日期無需調整。';
            }
          } else if (sync?.reason === 'history_exists' && !scheduleChanged) {
            // 開課日無變動但有歷史記錄阻擋（或 slots 無法解析）
            if (sync?.reconcile_skipped) {
              successMsg += ' 課程時段已更新，但部分未來堂次因狀態鎖定未同步時間，請至堂次列表確認。';
            } else {
              successMsg += ' 本課已有出缺勤/核准紀錄，為保留歷史資料未重排堂次。';
            }
          } else if (sync?.reason === 'start_date_unchanged' && !scheduleChanged) {
            successMsg += ' 開課日未變更，故未重排堂次。';
          } else if (sync?.reason === 'start_date_not_updated') {
            successMsg += ' 本次未更新開課日，故未重排堂次。';
          }
          const savedTitle = courseSaveResultTitle(submittedCourse?.Charge ?? submittedCourse?.charge, payload);
          showEditModal.value = false;
          await loadCourses();
          if (!current()) return;
          syncCourseManagerCourseFromList();
          if (courseManagerOpen.value && Number(courseManagerCourse.value?.id) === Number(id)) {
            editCourse(courseManagerCourse.value, { openModal: false, scheduleOnly: editScheduleOnly.value });
          }
          const billToast = billBehindFeeToast(payload); // #5930 (b)
          if (billToast) {
            toastRef.value?.show?.({ ...billToast, description: [billToast.description, sync?.warning].filter(Boolean).join('\n\n') });
          } else if (sync?.warning) {
            toastRef.value?.show?.({
              title: '部分堂次未同步',
              description: sync.warning,
              variant: 'warning',
              durationMs: 8000,
            });
          } else {
            toastRef.value?.show?.({ title: savedTitle, description: successMsg, variant: 'success', durationMs: 4000 });
          }
          return;
        }
        const err = await res.json().catch(() => ({}));
        if (!current()) return;
        // Laravel repeats the first validation error in both message and errors.
        const message = slotSaveErrorMessage(err?.conflicts, form.day_time_slots,
          humanizeApiErrorMessage(err?.message, '更新失敗，請檢查欄位後再試。'));
        const fields = Object.values(err?.errors || {}).flat().filter(Boolean).map(text => humanizeApiErrorMessage(text));
        const details = [...new Set(fields)].filter(text => text !== message).join(' ');
        editSaveError.value = {
          code: err?.code || '',
          // The clash itself shows under its slot row; this alert only points there.
          message,
          details,
          hint: editabilityNextStepLabel(editabilityNextStepForError(err)),
          nextStep: editabilityNextStepForError(err),
          transferPrefill: transferPrefillFromBlockedEdit(err, form, JSON.parse(originalSnapshot || '{}')),
          conflicts: Array.isArray(err?.conflicts) ? err.conflicts : [], // shown under the matching slot row (in-app #613)
        };
        // The settings alert already explains how to correct this date.
        if (err?.errors?.teacher_effective_date) return;
        toastRef.value?.show?.({
          title: '儲存失敗',
          description: [editSaveError.value.message, details, editSaveError.value.hint].filter(Boolean).join(' '),
          variant: 'error',
          durationMs: 8000,
        });
        return;
      }
    } catch (e) {
      if (!current()) return;
      editSaveError.value = {
        message: '連線失敗，請稍後再試。',
        details: e?.message || '',
      };
      toastRef.value?.show?.({
        title: '儲存失敗',
        description: [editSaveError.value.message, editSaveError.value.details].filter(Boolean).join(' '),
        variant: 'error',
        durationMs: 8000,
      });
      return;
    }
  }
  const endTime = computeEndTime(form.start_time, form.duration_hours);
  const { error } = await supabase.from('student-classes').update({
    subject: form.subject, teacher_id: form.teacher_id || null, class_type: form.class_type,
    rate_per_30min: form.rate_per_30min, remaining_sessions: form.remaining_sessions,
    days_of_week: form.days_of_week, start_time: form.start_time, end_time: endTime,
    payment_type: form.payment_type,
    first_class_date: form.first_class_date || null
  }).eq('id', id);
  if (!current()) return;
  if (error) {
    editSaveError.value = {
      message: '更新失敗，請檢查欄位後再試。',
      details: error?.message || '',
    };
    return;
  }
  editScheduleBaseline.value = null;
  showEditModal.value = false;
  await loadCourses();
  if (!current()) return;
  syncCourseManagerCourseFromList();
  if (courseManagerOpen.value && Number(courseManagerCourse.value?.id) === Number(id)) {
    editCourse(courseManagerCourse.value, { openModal: false });
  }
  alert('課程已更新。');
};

const confirmDeleteTarget = ref(null);
const deleteCourseSubmitting = ref(false);
const deleteCourseError = ref(null);
const deleteHistoryBlocked = computed(() =>
  ['course_has_history', 'course_has_payment_history'].includes(deleteCourseError.value?.code)
);
watch(confirmDeleteTarget, () => { deleteCourseError.value = null; });
const ledgerOpen = ref(false);
const ledgerStudentClassId = ref(null);
const ledgerInitialAction = ref(null);
const ledgerSheetEntry = ref(false);
const studentGroupTabs = ref({});
const studentBillingState = ref({});
const paymentSlipOpen = ref(false);
const paymentSlipStudentClassId = ref(null);

const isPaymentNoticeAvailable = (course) =>
  shouldShowPaymentAction(course) && isPaymentNoticeStatus(course?.payment_status);

const openPaymentSlip = (course) => {
  const studentClassId = Number(course?.id || 0);
  if (!isPaymentNoticeAvailable(course) || !studentClassId) return;
  paymentSlipStudentClassId.value = studentClassId;
  paymentSlipOpen.value = true;
};

const closePaymentSlip = () => {
  paymentSlipOpen.value = false;
  paymentSlipStudentClassId.value = null;
};

const studentGroupTab = (key) => studentGroupTabs.value[key] || 'courses';

const setStudentGroupTab = async (group, tab) => {
  studentGroupTabs.value = { ...studentGroupTabs.value, [group.key]: tab };
  if (tab === 'billing') {
    await loadStudentGroupBilling(group);
  }
};

const selectStudentGroupTab = async (group, tab, event) => {
  event?.stopPropagation?.();
  const next = new Set(expandedStudentGroups.value);
  next.add(group.key);
  expandedStudentGroups.value = next;
  await setStudentGroupTab(group, tab);
};

const handleStudentGroupTabKeydown = async (group, event) => {
  event.stopPropagation();
  const tablist = event.currentTarget;
  const tabKeys = ['courses', 'billing'];
  const currentTab = studentGroupTab(group.key);
  const currentIndex = tabKeys.indexOf(currentTab);
  if (currentIndex < 0) return;

  let nextIndex = currentIndex;
  if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
    nextIndex = (currentIndex + 1) % tabKeys.length;
  } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
    nextIndex = (currentIndex - 1 + tabKeys.length) % tabKeys.length;
  } else if (event.key === 'Home') {
    nextIndex = 0;
  } else if (event.key === 'End') {
    nextIndex = tabKeys.length - 1;
  } else {
    return;
  }

  event.preventDefault();
  const nextTab = tabKeys[nextIndex];
  await selectStudentGroupTab(group, nextTab);
  await nextTick();
  tablist?.querySelector(`[data-testid="student-tab-${nextTab}"]`)?.focus();
};

const loadStudentGroupBilling = async (group) => {
  const key = group?.key;
  if (!key) return;
  studentBillingState.value = {
    ...studentBillingState.value,
    [key]: { loading: true, error: '', rows: studentBillingState.value[key]?.rows || [], ledgerSummary: null },
  };
  try {
    const token = await getAccessToken();
    if (!token) {
      studentBillingState.value = {
        ...studentBillingState.value,
        [key]: { loading: false, error: '請重新登入後再查看帳務。', rows: [], ledgerSummary: null },
      };
      return;
    }
    const courses = [...activeCourses(group), ...historyCourses(group)];
    const anchorCourse = courses.find((course) => course?.id);
    const headers = { Accept: 'application/json' };
    const ledgerPromise = anchorCourse
      ? authedFetch(`/api/v1/accounting/ledger?student_class_id=${anchorCourse.id}`, { credentials: 'include', headers }, token)
      : null;
    const rows = await Promise.all(courses.map(async (c) => {
      const [invRes, rptRes] = await Promise.all([
        authedFetch(`/api/v1/student-classes/${c.id}/invoices`, { credentials: 'include', headers }, token),
        authedFetch(`/api/v1/payment-reports?student_class_id=${c.id}`, { credentials: 'include', headers }, token),
      ]);
      const invJson = await invRes.json().catch(() => ({}));
      const rptJson = await rptRes.json().catch(() => ({}));
      return {
        course: c,
        invoices: Array.isArray(invJson?.invoices) ? invJson.invoices : [],
        invoicesKnown: invRes.ok && Array.isArray(invJson?.invoices),
        reports: Array.isArray(rptJson?.data) ? rptJson.data : [],
        reportsKnown: rptRes.ok && Array.isArray(rptJson?.data),
      };
    }));
    const ledgerRes = await ledgerPromise;
    const ledgerJson = ledgerRes ? await ledgerRes.json().catch(() => ({})) : {};
    const ledgerInvoices = ledgerRes?.ok && Array.isArray(ledgerJson?.invoices) ? ledgerJson.invoices : [];
    studentBillingState.value = {
      ...studentBillingState.value,
      [key]: {
        loading: false, error: '',
        rows: rows.map(row => ({ ...row, sharedMonthlyBill: sharedMonthlyBillForRow(row, rows, ledgerInvoices) })),
        ledgerSummary: ledgerRes?.ok ? (ledgerJson?.summary || null) : null,
      },
    };
  } catch (e) {
    studentBillingState.value = {
      ...studentBillingState.value,
      [key]: { loading: false, error: e?.message || '帳務載入失敗，請稍後再試。', rows: [], ledgerSummary: null },
    };
  }
};

const studentBillingAnchorCourse = (group) => {
  const courses = [...activeCourses(group), ...historyCourses(group)];
  return courses.find((course) => course?.id && shouldShowPaymentAction(course))
    || courses.find((course) => course?.id)
    || null;
};

let ledgerCourseOpener = null;
const closeCourseLedger = async () => {
  ledgerOpen.value = false;
  const opener = ledgerCourseOpener;
  ledgerCourseOpener = null;
  if (opener) {
    await nextTick();
    if (opener.isConnected) opener.focus();
  }
};
const openLedgerForCourse = (course, initialAction = null) => {
  if (!course?.id) return;
  ledgerCourseOpener = courseManagerOpen.value && document.activeElement instanceof HTMLElement
    ? document.activeElement : null;
  ledgerStudentClassId.value = course.id;
  ledgerInitialAction.value = initialAction;
  // Step 3 of #4659: 登記收款/補登收款 open the entry form in a right-side sheet over the list (no ledger, no page switch).
  ledgerSheetEntry.value = initialAction === 'record' || initialAction === 'legacy-backfill';
  ledgerOpen.value = true;
};

async function closeAfterDeleteRefusal() {
  const course = confirmDeleteTarget.value;
  if (deleteCourseSubmitting.value || !course || !canCloseCourse(course)) return;
  confirmDeleteTarget.value = null;
  await courseCloseFlow.closeFromDrawer(course);
}

function openDeleteRefusalLedger() {
  const course = confirmDeleteTarget.value;
  if (deleteCourseSubmitting.value || !course) return;
  confirmDeleteTarget.value = null;
  openLedgerForCourse(course);
}

const executeDeleteCourse = async () => {
  if (deleteCourseSubmitting.value) return;
  const c = confirmDeleteTarget.value;
  if (!c) return;
  deleteCourseSubmitting.value = true;
  const fromLaravel = c.data_source === 'laravel' || c.branch_name != null || c.room_name != null || c.settlement_day != null;
  if (fromLaravel) {
    try {
      const token = await getAccessToken();
      if (token) {
        const res = await authedFetch(`/api/v1/student-classes/${c.id}`, {
          method: 'DELETE',
          credentials: 'include',
          headers: {}
        }, token);
        if (res.ok) {
          confirmDeleteTarget.value = null;
          courses.value = courses.value.filter(x => x.id !== c.id);
          if (courseManagerCourse.value && Number(courseManagerCourse.value.id) === Number(c.id)) {
            closeCourseManager();
          }
          toastRef.value?.show?.({ title: '已刪除', description: `${c.subject_name || c.subject || ''} 課程已刪除`, variant: 'success', durationMs: 3000 });
          return;
        }
        const err = await res.json().catch(() => ({}));
        deleteCourseError.value = { code: err?.code, message: err?.message || '刪除失敗，請稍後再試。' };
        toastRef.value?.show?.({ title: '刪除失敗', description: err?.message || '刪除失敗', variant: 'error', durationMs: 5000 });
        return;
      }
    } catch (e) {
      toastRef.value?.show?.({ title: '刪除失敗', description: e?.message || '請稍後再試', variant: 'error', durationMs: 5000 });
      return;
    } finally {
      deleteCourseSubmitting.value = false;
    }
  }
  try {
    await supabase.from('student-classes').delete().eq('id', c.id);
    confirmDeleteTarget.value = null;
    courses.value = courses.value.filter(x => x.id !== c.id);
    if (courseManagerCourse.value && Number(courseManagerCourse.value.id) === Number(c.id)) {
      closeCourseManager();
    }
  } finally {
    deleteCourseSubmitting.value = false;
  }
};

const submitBackfill = async () => {
  if (!backfillForm.value.student_id) { alert('請選擇學生'); return; }
  if (!backfillForm.value.teacher_id) { alert('請選擇老師'); return; }

  const form = backfillForm.value;
  const isSessionPayment = (form.payment_type || 'session') === 'session';
  const selectedLegacyDates = [...new Set((backfillSelectedDates.value || []).filter(Boolean))].sort();
  const derivedFirstClassDate = selectedLegacyDates[0] || null;
  const sessionsPurchased = Math.max(0, Number(form.sessions_purchased) || 0);
  const sessionsUsed = selectedLegacyDates.length;
  if (isSessionPayment && sessionsUsed === 0) {
    alert('請先在月曆勾選至少 1 個已上課日期');
    return;
  }
  if (isSessionPayment && sessionsPurchased <= 0) {
    alert('購買堂數需大於 0');
    return;
  }
  if (isSessionPayment && sessionsUsed > sessionsPurchased) {
    alert('已選上課日期不可超過購買堂數');
    return;
  }

  const endTime = computeEndTime(form.start_time, form.duration_hours);
  const remaining = Math.max(0, sessionsPurchased - sessionsUsed);
  const daysOfWeek = (form.days_of_week || []).length ? form.days_of_week : [];

  // 1. Create course record: try Laravel API first, then Supabase
  let created = false;
  let createdCourseId = null;
  let usedApi = false;
  let token = null;
  let directorId = null;
  try {
    const { data: { session: sess } } = await supabase.auth.getSession();
    token = sess?.access_token;
    directorId = sess?.user?.id || null;
    if (token && props.branchId) {
      usedApi = true;
      const body = {
        student_id: form.student_id,
        subject: form.subject,
        teacher_id: form.teacher_id || null,
        class_type: form.class_type,
        rate_per_30min: form.rate_per_30min,
        duration_hours: form.duration_hours,
        payment_type: form.payment_type || 'session',
        sessions_purchased: sessionsPurchased,
        remaining_sessions: isSessionPayment ? sessionsPurchased : remaining,
        settlement_day: form.payment_type === 'monthly' ? form.settlement_day : null,
        monthly_sessions: form.payment_type === 'monthly' ? form.monthly_sessions : null,
        first_class_date: derivedFirstClassDate,
        days_of_week: daysOfWeek,
        start_time: form.start_time,
        end_time: endTime,
        room_id: form.room_id || null,
        Memo: form.memo || null,
        skip_auto_sessions: isSessionPayment,
      };
      const res = await authedFetch('/api/v1/student-classes', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
      }, token);
      if (res.ok) {
        const createdBody = await res.json().catch(() => ({}));
        const createdEntity = createdBody?.data ?? createdBody?.course ?? createdBody ?? {};
        createdCourseId = createdEntity?.ID ?? createdEntity?.id ?? createdBody?.ID ?? createdBody?.id ?? null;
        created = true;
      } else {
        const err = await res.json().catch(() => ({}));
        alert('補登失敗: ' + (err?.message || '請稍後再試'));
        return;
      }
    }
  } catch (e) {
    alert('補登失敗：' + (e?.message || '請稍後再試'));
    return;
  }

  if (!created) {
    const insertPayload = {
      student_id: form.student_id,
      branch_id: props.branchId,
      subject: form.subject,
      teacher_id: form.teacher_id || null,
      class_type: form.class_type,
      rate_per_30min: form.rate_per_30min,
      duration_hours: form.duration_hours,
      payment_type: form.payment_type || 'session',
      sessions_purchased: sessionsPurchased,
      remaining_sessions: remaining,
      start_time: form.start_time,
      end_time: endTime,
      days_of_week: daysOfWeek.length ? daysOfWeek : undefined,
      day_of_week: daysOfWeek.length ? daysOfWeek[0] : 0
    };
    if (derivedFirstClassDate) insertPayload.first_class_date = derivedFirstClassDate;
    if (form.room_id != null) insertPayload.room_id = form.room_id;
    if (form.memo) insertPayload.memo = form.memo;
    const { error } = await supabase.from('student-classes').insert([insertPayload]);
    if (error) {
      alert('補登失敗: ' + error.message);
      return;
    }
  }

  // 2. 若走 Laravel API，將勾選的歷史日期直接補登為已核准並扣堂
  if (usedApi && isSessionPayment && selectedLegacyDates.length > 0 && (!createdCourseId || !token)) {
    alert('課程已建立，但無法取得課程 ID，請重新整理後確認剩餘堂數。');
    return;
  }

  if (usedApi && isSessionPayment && selectedLegacyDates.length > 0 && createdCourseId && token) {
    if (!directorId) {
      const meRes = await authedFetch('/api/v1/me', {
        credentials: 'include',
        headers: { 'Accept': 'application/json' },
      }, token).catch(() => null);
      if (meRes?.ok) {
        const me = await meRes.json().catch(() => ({}));
        directorId = me?.id ?? null;
      }
    }
    if (!directorId) {
      alert('課程已建立，但無法取得操作者身分，請重新登入後再補登上課日期。');
      return;
    }
    const bulkRes = await authedFetch('/api/v1/learning-records/bulk-backdoor-approve', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        StudentClassID: createdCourseId,
        TeacherID: Number(form.teacher_id),
        session_dates: selectedLegacyDates,
      })
    }, token);
    if (!bulkRes.ok) {
      const bulkErr = await bulkRes.json().catch(() => ({}));
      alert('課程已建立，但補登上課日期失敗：' + (bulkErr?.message || '請到學習評量頁補登'));
      return;
    }

    // 以使用者勾選日期為最終依據，確保剩餘堂數與補登堂數一致。
    const syncRemainingRes = await authedFetch(`/api/v1/student-classes/${createdCourseId}`, {
      method: 'PUT',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ remaining_sessions: remaining })
    }, token).catch(() => null);
    if (!syncRemainingRes?.ok) {
      alert('課程與補登日期已建立，但剩餘堂數同步失敗，請重新整理後檢查。');
      return;
    }
  }

  // 3. Update student remaining lessons
  await supabase.from('students')
    .update({ remaining_lessons: remaining })
    .eq('id', form.student_id);

  alert('補登成功！');
  showBackfillModal.value = false;
  resetBackfillDatePicker();
  backfillForm.value = {
    student_id: '', subject: 'Math', teacher_id: '', class_type: 'one_on_one',
    rate_per_30min: 500, duration_hours: 2,
    payment_type: 'session', sessions_purchased: 8, sessions_used: 0,
    settlement_day: null, monthly_sessions: null,
    days_of_week: [],
    start_time: '16:00', end_time: '18:00',
    room_id: null, memo: ''
  };
  loadCourses();
};

watch(() => props.branchId, () => {
  if (showManualSessionModal.value) {
    handoffNarrowedList.value = false;
    closeManualSessionModal();
    manualSessionCheck.value = null;
    manualSessionCourse.value = null;
  }
  showPurchaseModal.value = false;
  teachers.value = [];
  if (trustStudentId.value) applyExplicitNav({ ...filters.value, name: '' });
  courseListBranchId = null;
  loadCourses();
  loadStudents();
  loadTeachers();
  loadPartnerCampuses();
});
watch(
  () => [props.initialTeacherId, teachers.value],
  () => {
    const id = props.initialTeacherId;
    if (id == null || id === '') return;
    const t = (teachers.value || []).find((x) => String(x.id) === String(id));
    applyExplicitNav({ teacher_id: String(id), teacher_name: (t && (t.username || t.name || t.Name)) || '' });
    loadCourses(1);
    emit('clear-initial-teacher');
  },
  { immediate: true },
);
watch(coursesLoading, (loading) => {
  if (loading || !pendingLessonsCourseId.value) return;
  const studentId = Number(convertTrialStudentId.value) || 0;
  const course = courses.value.find((c) => c.id === pendingLessonsCourseId.value
    && (!studentId || Number(c.student_id ?? c.StudentID) === studentId));
  const sessionId = pendingLessonSessionId.value;
  pendingLessonsCourseId.value = 0;
  pendingLessonSessionId.value = null;
  convertTrialStudentId.value = null;
  if (course) openCourseManager(course, 'sessions', { sessionId });
  else courseNavigationError.value = '無法定位指定課程，請確認連結、分校權限或重新整理後再試。';
});
watch(coursesLoading, (loading) => {
  if (loading || !pendingManualSessionId.value) return;
  const course = courses.value.find((c) => c.id === pendingManualSessionId.value);
  const { quickAdd = false, slot = null } = pendingLesson ?? {};
  pendingManualSessionId.value = 0;
  pendingLesson = null;
  convertTrialStudentId.value = null;
  if (course) {
    handoffNarrowedList.value = true;
    if (quickAdd) openQuickAddSessionModal(course, slot);
    else openManualSessionModal(course, slot);
    return;
  }
  alert('找不到這門課，請清除篩選後在課程卡按「排課」。');
  loadCourses(1);
});
watch(coursesLoading, (loading) => {
  if (loading || !pendingConvertTrialId.value) return;
  const trial = courses.value.find((c) => c.id === pendingConvertTrialId.value && c.class_type === 'trial');
  pendingConvertTrialId.value = 0;
  convertTrialStudentId.value = null;
  if (trial) openPurchaseModal(trial);
});
watch(
  () => [props.initialStudentId, props.initialCourseId, props.initialStudentName, props.initialSessionId],
  () => {
    const name = String(props.initialStudentName || '').trim();
    const sid = props.initialStudentId;
    if (!name && (sid == null || sid === '')) return;
    applyExplicitNav({ name: name.slice(0, 40) });
    pendingLessonsCourseId.value = 0;
    pendingLessonSessionId.value = null;
    // in-app #374: Students sends trial 「轉為正式課程」 here. Consumed by the coursesLoading watcher
    // below, so it survives the mount-time reload (stale requests never set coursesLoading=false).
    if (props.initialCourseIntent === 'convert-trial') {
      pendingConvertTrialId.value = Number(props.initialCourseId) || 0;
      convertTrialStudentId.value = sid ?? null;
    } else if (props.initialCourseIntent === 'lessons') {
      // A new explicit destination replaces the old one, including during a failed/slow lookup.
      closeCourseManager();
      courses.value = [];
      pendingLessonsCourseId.value = Number(props.initialCourseId) || 0;
      pendingLessonSessionId.value = props.initialSessionId;
      convertTrialStudentId.value = sid ?? null;
    } else if (['manual-session', 'quick-add'].includes(props.initialCourseIntent)) {
      pendingManualSessionId.value = Number(props.initialCourseId) || 0;
      pendingLesson = { quickAdd: props.initialCourseIntent === 'quick-add', slot: props.initialLessonSlot };
      convertTrialStudentId.value = sid ?? null;
    }
    loadCourses(1);
    emit('clear-initial-student');
  },
  { immediate: true },
);
// 課程查找 C-PR2: the row renders one primary + ⋯ from the shared action model (docs/plans/2026-10-08-course-finder-actions.md).
// A lesson can still be moved when it is today or later and not already attended / absent / on leave / cancelled.
const MOVABLE_BLOCKED = new Set(['completed', 'absent', 'leave', 'leave-requested', 'cancelled']);
const isLessonMovable = (c, u) => String(u?.date || '').slice(0, 10) >= todayYmd.value
  && !MOVABLE_BLOCKED.has(getSessionStateClass(c, String(u.date || '').slice(0, 10), u.id));
function upcomingLessonOptions(c, limit = 6) {
  return [...(primarySessionUnits(c) || [])]
    .filter((u) => isLessonMovable(c, u))
    .sort((a, b) => String(a.date).localeCompare(String(b.date)))
    .slice(0, limit)
    .map((u) => ({ key: sessionRowKey(u), date: String(u.date).slice(0, 10), id: u.id, unit: u, label: formatSessionChipDate(u) }));
}
const lessonPicker = ref(null); // { course, mode, options, busy }: no selection stored, see lessonPickerView
// The lesson being acted on is whatever the open dialog shows: the lesson form, or the 代課 picker's context.
const currentLesson = () => (showSessionEditModal.value
  ? { id: sessionEditForm.value.session_id, date: sessionEditForm.value.session_date, start: sessionEditForm.value.start_time }
  : { id: substituteV2SessionId.value, date: substituteV2Context.value?.session_date, start: substituteV2Context.value?.start_time });
const lessonPickerView = computed(() => (lessonPicker.value
  ? { ...lessonPicker.value, key: lessonPickerKey(lessonPicker.value, currentLesson()) }
  : null));
const canOpenLesson = (c, u) => Boolean(u?.id) || canMaterializeProjectedSession(c);
watch([showSessionEditModal, showSubstituteV2Modal], ([edit, sub]) => { if (!edit && !sub) lessonPicker.value = null; });
const { rowModel: rowModelFor, runRowAction, moveLesson, pickLesson } = useCourseRowActions({
  paymentActionLabel: (c) => (shouldShowPaymentAction(c) ? paymentNextActionLabel(c) : ''), onPaymentNextAction,
  upcomingLessonOptions, openSessionEdit, canOpenLesson, currentLesson,
  setLessonPicker: (v) => { lessonPicker.value = v; },
  getLessonPicker: () => lessonPicker.value,
  effectiveClosedReason, planningStatusVisible, planningStatusFor, isSessionMode, isMonthlyMode, isManualOccurrenceCourse,
  canQuickAddSession, quickAddDisabledReason, canCloseCourse, purchaseActionIsRenew, purchaseActionLabel, isPackageMember,
  isPaymentNoticeAvailable, canSiblingTransfer, canSubjectCredit, featureSubstituteV2,
  isDetailsOpen: (c) => expandedDates.value.has(c.id),
  isSessionEditOpen: () => showSessionEditModal.value,
  requestDelete: (c) => { confirmDeleteTarget.value = c; },
  openCourseTransfer: (c) => openCourseTransfer(c), openSiblingTransfer, openSubjectCredit,
  openSessionEditFromAction, startSessionReschedule, startSubstitute, openSubstituteV2FromEdit,
  editCourse, toggleDatesAndMakeups, requestCoursePause, closeCourseInPlace, openManualSessionModal,
  openQuickAddSessionModal, duplicateCourseForTeacher, openCommercialPurchaseEntry, openContractAdjustmentModal,
  openContractRevertModal, openPackageConversionPreview, openPaymentSlip, openTuitionLedger,
});
// Row model for the simplified 課程管理 row (#4659 step 5).
// The course manager has no inline 詳情 row, so its rows offer no 詳情 item.
const simpleRowModel = (c) => rowModelFor(c, { simple: true, details: !courseManagerEnabled });
// Dashboard drill-down context; read on mount and on every return to the kept-alive page.
function consumeTrustFocus() {
  try {
    const raw = sessionStorage.getItem('alltrue_ops_trust_focus');
    if (!raw) return false;
    sessionStorage.removeItem('alltrue_ops_trust_focus');
    const focus = JSON.parse(raw);
    const ageMs = Date.now() - Number(focus?.at || 0);
    if (!(ageMs >= 0 && ageMs < 5 * 60 * 1000)) return false;
    const id = Number(focus.student_id);
    const studentId = Number.isSafeInteger(id) && id > 0 ? id : 0;
    if (!focus.student_name && !studentId && focus.clear_filters !== true) return false;
    if (focus.student_name) applyExplicitNav({ name: String(focus.student_name).slice(0, 40) });
    else applyExplicitNav({});
    trustStudentId.value = studentId;
    courses.value = [];
    courseListBranchId = null;
    return true;
  } catch (_) { return false; }
}
let unregisterDiagnostics = () => {};
onMounted(() => {
  consumeTrustFocus();
  // Rows of another campus are never reported: a switch empties the snapshot until its own list has loaded (in-app #540).
  unregisterDiagnostics = registerPageDiagnostics('course-mgmt', () => (courseListBranchId === props.branchId
    ? buildCourseListSnapshot({ source: courseListSource, courses: courses.value })
    : buildCourseListSnapshot({ source: null, courses: [] })));
  loadCourses(); loadStudents(); loadTeachers(); loadSubjects(); loadPartnerCampuses();
  document.addEventListener('click', closeActionMenu);
});
// Kept alive by App.vue: a hidden page must not listen to the document or hold the body scroll lock.
let wasHidden = false;
onDeactivated(() => {
  wasHidden = true;
  showPurchaseModal.value = false;
  restoreCancelledUnit.value = null;
  document.removeEventListener('click', closeActionMenu);
  pageVisible = false;
  syncScrollLock();
});
onActivated(() => {
  clockTick.value += 1;
  if (!wasHidden) return;
  wasHidden = false;
  pageVisible = true;
  syncScrollLock();
  document.addEventListener('click', closeActionMenu);
  void loadPartnerCampuses();
  if (consumeTrustFocus()) { void loadCourses(1); return; }
  if (!coursesLoading.value) { quietRefreshNext = true; void loadCourses(pagination.value.page); } // stale-while-revalidate, rows stay on screen
});
onUnmounted(() => {
  unregisterDiagnostics();
  monthlySummary.dispose();
  document.removeEventListener('click', closeActionMenu);
  clearTimeout(_quickAddCheckTimer);
  quickAddCheckController?.abort();
  manualSessionCheckController?.abort();
  // #143：聚焦單一學生時會 lockScroll（body position:fixed/overflow:hidden）。
  // 若使用者在「聚焦中」直接切換頁面，元件卸載不會觸發 focusedStudentKey watcher，
  // scroll lock 會洩漏並殘留在 body，導致之後的頁面看起來像蓋了一層灰白遮罩、無法點選/捲動。
  // 卸載時若仍處於聚焦狀態，補一次解除以平衡計數。
  pageVisible = false;
  syncScrollLock();
});
</script>

<style scoped>
.course-page {
  position: relative;
}
.course-stats-disclosure summary {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 44px;
  padding: 0;
  color: var(--ds-ink);
  cursor: pointer;
  list-style: none;
}
.course-stats-disclosure summary::-webkit-details-marker { display: none; }
.course-stats-disclosure summary > .material-symbols-outlined { color: var(--ds-ink-mute); font-size: 20px; margin-left: auto; transition: transform 160ms ease; }
.course-stats-disclosure[open] summary > .material-symbols-outlined { transform: rotate(180deg); }
.course-stats-disclosure summary:focus-visible { outline: 3px solid var(--ds-primary); outline-offset: 2px; border-radius: 12px; }
.course-stats-disclosure__hint { min-width: 0; overflow: hidden; color: var(--ds-ink-secondary); text-overflow: ellipsis; white-space: nowrap; }

.course-lens-guidance {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  margin-top: 18px;
  padding: 12px 14px;
  border: 1px solid color-mix(in srgb, var(--ds-primary) 40%, var(--ds-hairline));
  border-radius: var(--ds-radius-lg);
  background: var(--ds-primary-wash);
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-caption);
  line-height: 1.5;
}

.course-lens-guidance__icon {
  flex: 0 0 auto;
  color: var(--ds-primary-text);
  font-size: 20px;
}

.course-lens-guidance strong {
  margin-right: 6px;
  color: var(--ds-ink);
}

.course-tools-menu {
  position: relative;
}

.course-tools-menu__summary {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  list-style: none;
}

.course-tools-menu__summary::-webkit-details-marker {
  display: none;
}

.course-tools-menu__summary::after {
  content: '▾';
  font-size: 11px;
  transition: transform 0.15s ease;
}

.course-tools-menu[open] .course-tools-menu__summary::after {
  transform: rotate(180deg);
}

.course-tools-menu__panel {
  position: absolute;
  z-index: 8;
  top: calc(100% + 6px);
  right: 0;
  display: grid;
  gap: 4px;
  min-width: 180px;
  padding: 6px;
  border: 1px solid var(--ds-hairline);
  border-radius: 12px;
  background: var(--ds-canvas);
  box-shadow: var(--ds-shadow-md, 0 8px 24px rgba(15, 23, 42, 0.12));
}

.course-tools-menu__panel .btn-soft {
  display: flex;
  align-items: center;
  width: 100%;
  border: 0;
  border-radius: 8px;
  text-align: left;
}

.course-tools-menu__panel .btn-soft:hover {
  background: var(--ds-canvas-soft);
}

.btn-soft {
  border: 1px solid var(--ds-hairline);
  background: var(--ds-canvas);
  color: var(--ds-ink-secondary);
  border-radius: 999px;
  padding: 9px 14px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: var(--transition);
}

.btn-soft:hover {
  border-color: var(--ds-hairline-input);
  color: var(--ds-ink);
  background: var(--ds-canvas-soft);
}

.btn-icon {
  font-size: 1em;
}

/* ----- Filters (Epic D denser ops) ----- */

.filter-field label {
  font-size: 11px;
  font-weight: 600;
  color: var(--ds-ink-mute);
  margin-bottom: 4px;
}

.filter-field input,
.filter-field select {
  padding: 7px 10px;
  border-radius: 6px;
  font-size: 13px;
  border: 1px solid var(--ds-hairline-input);
  background: var(--ds-canvas);
  color: var(--ds-ink);
}

.course-filter-clear {
  align-self: end;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  min-height: 34px;
  padding: 7px 11px;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-pill);
  background: var(--ds-canvas);
  color: var(--ds-ink-secondary);
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  transition: var(--transition);
}

.course-filter-clear:hover {
  border-color: var(--ds-primary);
  background: var(--ds-primary-wash);
  color: var(--ds-primary-text);
}

.course-filter-clear:focus-visible,
.btn-soft:focus-visible {
  outline: 3px solid var(--ds-focus-ring);
  outline-offset: 2px;
}

.fade-enter-active, .fade-leave-active { transition: opacity 0.3s; }
.fade-enter-from, .fade-leave-to { opacity: 0; }

/* ----- Table ----- */
.table-card {
  padding: 0;
  overflow: visible;
  margin-top: 0;
  border-radius: 12px;
  border: 1px solid var(--ds-hairline);
  background: var(--ds-canvas);
  box-shadow: var(--ds-shadow-1);
}

.table-wrap {
  overflow-x: auto;
  max-height: 70vh;
  overflow-y: auto;
}

.grouped-course-list {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.grouped-course-list.focus-fullscreen-mode {
  position: fixed;
  inset: 0;
  z-index: 1000;
  background: var(--ds-canvas);
  overflow-y: auto;
  overscroll-behavior: contain;
  -webkit-overflow-scrolling: touch;
  padding: 16px;
  gap: 12px;
}
.grouped-course-list.focus-fullscreen-mode .group-table-wrap,
.grouped-course-list.focus-fullscreen-mode .table-wrap {
  max-height: none;
  overflow-y: visible;
}

.focus-mode-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 8px 14px;
  margin-bottom: 8px;
  background: var(--ds-info-wash);
  border: 1px solid var(--ds-primary);
  border-radius: 8px;
  font-size: 13px;
  color: var(--ds-primary-text);
}
.focus-mode-banner button {
  font-size: 12px;
  padding: 3px 10px;
  border: 1px solid var(--ds-primary);
  border-radius: 999px;
  background: var(--ds-canvas);
  color: var(--ds-primary-text);
  cursor: pointer;
}
.focus-mode-banner button:hover { background: var(--ds-primary-wash); }

.group-table-wrap {
  border-top: 1px solid var(--border);
  max-height: 56vh;
}


.detail-summary { display: grid; gap: 4px; margin-bottom: 8px; }

.subject-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

/* #2007 phase 2: was font-weight 800 — same visual weight as the subject/
   class-type tags above it, so nothing signalled which line was primary.
   Demoted so the tags read first, price second (Cal.com text-emphasis vs
   text-subtle pattern). */

.memo-line {
  margin-top: 4px;
  font-size: 13px;
  color: var(--ds-ink-mute);
  line-height: 1.4;
  word-break: break-word;
}

.payment-summary-line {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  column-gap: 4px;
  row-gap: 2px;
  margin-top: 4px;
  font-size: 12px;
  color: var(--ds-success);
  line-height: 1.45;
  overflow-wrap: anywhere;
}

.payment-summary-label {
  font-weight: 800;
}

/* ── Enterprise-style paused notice row ─────────────────────────── */

.dates-row-paused .dates-panel {
  margin-top: 2px;
  padding-left: 12px;
  background: var(--ds-primary-wash);
  border-radius: 8px;
}

.schedule-slot-lines {
  display: flex;
  flex-direction: column;
  gap: 4px;
  align-items: flex-start;
}

.schedule-slot-line {
  line-height: 1.35;
}

/* #2007 phase 2: one badge line, one tone-coded chip — replaces the old
   schedule-drift-badge/contract-exception-badge/usage-balance-warning trio
   that stacked inline after the schedule text. */


.cell-actions {
  white-space: nowrap;
  min-width: 128px;
}

.action-btns-row {
  display: flex;
  gap: 6px;
  align-items: center;
}

.action-btns-row--model { justify-content: flex-start; flex-wrap: nowrap; }
.action-btns-row--model .course-primary-action { min-height: 40px; white-space: nowrap; }
@media (max-width: 640px) {
  .action-btns-row--model { width: 100%; }
  .action-btns-row--model .course-primary-action { flex: 1 1 auto; min-height: 44px; }
  .action-btns-row--model :deep(.am__trigger) { min-width: 44px; min-height: 44px; }
}

.action-menu-wrapper {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
}


.action-dropdown {
  position: static;
  margin-top: 6px;
  min-width: 170px;
  max-height: 260px;
  overflow-y: auto;
  background: rgba(15, 23, 42, 0.96);
  border: 1px solid rgba(125, 211, 252, 0.22);
  border-radius: 14px;
  box-shadow: 0 22px 48px rgba(15, 23, 42, 0.34);
  z-index: 1;
  padding: 4px 0;
  animation: dropdown-fade 0.12s ease;
}

@keyframes dropdown-fade {
  from { opacity: 0; transform: translateY(-4px); }
  to { opacity: 1; transform: translateY(0); }
}

.action-dropdown-item {
  display: block;
  width: 100%;
  padding: 10px 16px;
  border: none;
  background: none;
  text-align: left;
  font-size: 14px;
  color: #e2e8f0;
  cursor: pointer;
  white-space: nowrap;
}

.action-dropdown-item:hover {
  background: rgba(245, 124, 0, 0.10);
}

.action-dropdown-resume {
  color: var(--ds-primary-text);
  font-weight: 600;
}

.action-dropdown-danger {
  color: #dc2626;
}

.action-dropdown-danger:hover {
  background: #fef2f2;
}

.action-section-label {
  margin: 0;
  padding: 6px 14px 4px;
  font-size: 0.7em;
  font-weight: 900;
  color: #7dd3fc;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}
.action-section-label--danger {
  color: #f87171;
}
.action-icon {
  display: inline-block;
  width: 18px;
  text-align: center;
  margin-right: 4px;
  font-size: 13px;
}

button.danger {
  background: var(--ds-danger);
  color: var(--ds-on-primary);
  border: none;
  border-radius: 8px;
  padding: 8px 18px;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition: background 0.15s;
}

button.danger:hover:not(:disabled) {
  background: #b91c1c;
}

button.danger:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.action-dropdown-divider {
  margin: 4px 0;
  border: none;
  border-top: 1px solid #e2e8f0;
}

.payment-status-and-action {
  display: grid;
  justify-items: start;
  gap: 6px;
  min-width: 0;
}
.course-contract-list { min-width: 0; }
.payment-anomaly-hint {
  display: inline-block;
  margin-left: 6px;
  color: var(--ds-danger);
  font-size: 12px;
  font-weight: 700;
}

.btn-toggle {
  white-space: nowrap;
  border-radius: 999px;
  border: 1px solid rgba(15, 23, 42, 0.12);
  background: linear-gradient(135deg, var(--ds-canvas), var(--ds-canvas-soft));
  color: var(--ds-ink);
  font-weight: 800;
}

/* ----- Empty state ----- */

.empty-icon { font-size: 2.5rem; color: var(--ds-ink-secondary); }





.editability-action-panel {
  display: grid;
  gap: 10px;
  margin: 0 0 16px;
  padding: 12px;
  border: 1px solid var(--ds-warning);
  border-radius: 12px;
  background: var(--ds-warning-wash);
  color: var(--ds-ink);
}
.editability-action-panel__intro,
.editability-action-row {
  display: flex;
  align-items: flex-start;
  gap: 10px;
}
.editability-action-panel__intro {
  flex-direction: column;
  gap: 3px;
  font-size: 13px;
  line-height: 1.5;
}
.editability-action-panel__intro span,
.editability-action-row__fields,
.editability-action-row__description {
  color: var(--ds-ink-mute);
  font-size: 12px;
  line-height: 1.45;
}
.editability-action-row {
  justify-content: space-between;
  padding-top: 10px;
  border-top: 1px solid color-mix(in srgb, var(--ds-warning) 30%, transparent);
}
.editability-action-row__copy {
  display: grid;
  gap: 2px;
  min-width: 0;
}
.editability-action-row__copy > strong {
  font-size: 13px;
  line-height: 1.45;
}
.editability-action-row__button {
  flex: 0 0 auto;
  white-space: nowrap;
}

.billing-correction-affected-sessions {
  margin: 10px 0 0;
  padding-left: 20px;
  display: grid;
  gap: 4px;
}

.billing-correction-calendar-action {
  min-height: 44px;
  margin-top: 12px;
}

.form-section {
  margin-bottom: 20px;
}

.small.danger {
  background: var(--ds-danger-wash);
  color: var(--ds-danger);
  border: 1px solid var(--ds-danger-line);
}
.small.danger:hover { background: var(--ds-danger-wash); color: var(--ds-danger); }

@media (max-width: 640px) {

  .course-tools-menu[open] {
    width: 100%;
  }

  .course-tools-menu__panel {
    position: static;
    margin-top: 6px;
  }

  .course-lens-guidance {
    display: grid;
    grid-template-columns: auto 1fr;
  }

  .course-filter-clear {
    width: 100%;
  }
  .cell-actions {
    min-width: 90px;
  }
  .detail-meta {
    gap: 4px 12px;
  }
}

.detail-panel {
  padding: 16px 18px;
  background:
    radial-gradient(circle at top right, rgba(14,165,233,0.12), transparent 36%),
    linear-gradient(180deg, #f8fbff, #f1f5f9);
  border: 1px solid rgba(148, 163, 184, 0.22);
  border-radius: 16px;
  margin: 2px 10px 10px;
  box-shadow: inset 0 1px 0 rgba(255,255,255,0.82);
}

.detail-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 20px;
  margin-bottom: 12px;
  padding-bottom: 10px;
  border-bottom: 1px solid rgba(148, 163, 184, 0.18);
  font-size: 13px;
  color: var(--text);
}

.detail-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 9px;
  border-radius: 999px;
  background: rgba(255,255,255,0.76);
  border: 1px solid rgba(148, 163, 184, 0.18);
}

.detail-label {
  font-size: 11px;
  font-weight: 900;
  color: var(--ds-ink-mute);
  text-transform: uppercase;
  letter-spacing: 0.05em;
}

.dates-row td { padding: 0; }
.pending-makeups-panel {
  margin-top: 4px;
  padding: 10px 14px;
  background: var(--ds-primary-wash);
  border: 1px solid var(--ds-warning-line);
  border-radius: 8px;
}
.pending-makeups-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--ds-warning);
  display: block;
  margin-bottom: 8px;
}
.pending-makeups-list { display: flex; flex-direction: column; gap: 6px; }
.pending-makeup-row { display: flex; align-items: center; gap: 12px; }
.pending-makeup-date { font-size: 13px; color: var(--ds-ink-secondary); flex: 1; }
.pending-makeup-cancel {
  font-size: 12px;
  padding: 3px 10px;
  border: 1px solid var(--ds-danger);
  color: var(--ds-danger);
  background: var(--ds-canvas);
  border-radius: 6px;
  cursor: pointer;
  white-space: nowrap;
}
.pending-makeup-cancel:hover { background: var(--ds-danger-wash); }
.dates-panel {
  background:
    linear-gradient(180deg, rgba(248,251,255,0.98), rgba(241,245,249,0.92));
  border-top: 1px solid rgba(148, 163, 184, 0.16);
  padding: 12px 16px 14px;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 10px;
  font-size: 13px;
}
.dates-panel-heading {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 8px 12px;
}
.dates-panel-title {
  font-size: 13px;
  font-weight: 700;
  color: var(--ds-ink-secondary);
  line-height: 1.4;
}
.drift-hint {
  display: inline-block;
  max-width: 100%;
  box-sizing: border-box;
  overflow-wrap: anywhere;
  line-height: 1.65;
  font-size: 13px;
  color: var(--ds-warning);
  background: var(--ds-warning-wash);
  border-radius: 4px;
  padding: 1px 6px;
  font-weight: 500;
}
.drift-hint button {
  min-height: 44px;
  white-space: normal;
}
.drift-hint.drift-hint-info {
  padding: 6px 10px;
  color: #1e40af;
  background: #dbeafe;
}
.session-load-error-hint {
  color: var(--ds-danger);
  background: var(--ds-danger-wash);
}
.session-chip-filter { display: flex; flex-wrap: wrap; gap: 4px; margin: 8px 0 4px; }
.dates-chip-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 8px;
}
.date-chip {
  background: linear-gradient(135deg, var(--ds-canvas), var(--ds-canvas-soft));
  border: 1px solid rgba(147, 197, 253, 0.9);
  border-radius: 999px;
  padding: 5px 10px;
  font-size: 12px;
  color: #1d4ed8;
  white-space: nowrap;
  cursor: help;
  transition: transform 0.15s ease, box-shadow 0.15s ease;
  display: inline-flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
  font: inherit;
  font-size: 12px;
  line-height: inherit;
}
.date-chip-clickable {
  cursor: pointer;
}
/* Phone width: the chip row sits in a ~185px panel; let a chip (and its 合約期間外 badge) wrap instead of running off the card. */
@media (max-width: 480px) {
  .dates-chip-grid .date-chip {
    flex-shrink: 1;
    flex-wrap: wrap;
    white-space: normal;
    max-width: 100%;
    border-radius: var(--ds-radius-lg);
  }
}
/* Projected chips: dashed affordance + "預排" label (not the same as materialized). */
.date-chip.date-chip--projected {
  min-height: 44px;
  border-style: dashed;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
}
.date-chip.date-chip--projected .chip-date {
  color: var(--ds-ink-secondary);
}
.chip-state.chip-state--outside {
  color: var(--ds-ink-secondary);
  background: var(--ds-canvas-soft);
  white-space: nowrap;
}
.chip-state--projected {
  color: var(--ds-ink-secondary) !important;
  background: var(--ds-canvas-soft) !important;
}
.chip-seq {
  font-weight: 700;
  color: var(--ds-ink);
  font-size: 11px;
  background: #dbeafe;
  border-radius: 999px;
  padding: 1px 6px;
}
.chip-date {
  color: #1d4ed8;
}
.chip-state {
  font-size: 11px;
  color: var(--ds-warning);
  background: var(--ds-warning-wash);
  border-radius: 999px;
  padding: 1px 5px;
}
.chip-note-text {
  display: block;
  font-size: 11px;
  color: #6366f1;
  margin-top: 3px;
  font-style: italic;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 160px;
}
.notes-toggle-btn {
  font-size: 11px;
  padding: 2px 8px;
  border: 1px solid var(--ds-hairline);
  border-radius: 999px;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-secondary);
  cursor: pointer;
  white-space: nowrap;
}
.notes-toggle-btn:hover { background: var(--ds-canvas); }
.date-chip:hover {
  transform: translateY(-1px);
  box-shadow: 0 10px 22px rgba(14, 165, 233, 0.14);
}
.date-chip.date-chip--projected:hover {
  transform: translateY(-1px);
  box-shadow: var(--ds-shadow-1);
}
.date-chip.completed {
  background: var(--ds-success-wash);
  border-color: var(--ds-success-line);
  color: var(--ds-success);
}
.date-chip.completed .chip-date {
  color: var(--ds-success);
}
.date-chip.leave {
  background: var(--ds-warning-wash);
  border-color: #fb923c;
  color: var(--ds-warning);
  font-weight: 600;
}
.date-chip.absent {
  background: var(--ds-danger-wash);
  border-color: var(--ds-danger-line);
  color: var(--ds-danger);
}
.date-chip.cancelled {
  background: var(--ds-surface-2);
  border-color: var(--ds-hairline);
  color: var(--ds-ink-mute);
}
.date-chip.scheduled-capacity-full {
  background: var(--ds-canvas-soft);
  border-color: var(--ds-hairline);
  color: var(--ds-ink-mute);
}
.date-chip.scheduled-capacity-full .chip-date {
  color: var(--ds-ink-mute);
}
.date-chip.exception {
  background: #eef2ff;
  border-color: #a5b4fc;
  color: #3730a3;
  font-weight: 700;
}
.date-chip.exception .chip-state {
  color: #3730a3;
  background: #c7d2fe;
}
.date-chip.over-quota {
  background: var(--ds-danger-wash);
  border-color: var(--ds-danger-line);
  color: var(--ds-danger);
  font-weight: 800;
}
.date-chip.over-quota .chip-state {
  color: var(--ds-on-primary);
  background: var(--ds-danger);
}
.course-paused td {
  background: var(--ds-primary-wash);
  box-shadow: inset 3px 0 0 var(--ds-brand-amber);
  color: var(--ds-ink-secondary);
}

.btn-resume-primary {
  background: var(--ds-primary);
}

.tag-package-hint {
  font-size: 0.7em;
  color: #6d28d9;
  font-weight: 400;
}

/* ── Empty active courses state ── */
.empty-active-courses {
  padding: 28px 16px !important;
  text-align: center;
  border-bottom: none !important;
  background: linear-gradient(180deg, rgba(248,250,252,0.82), rgba(255,255,255,0.96));
}
.empty-active-courses__inner {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  max-width: 320px;
  margin: 0 auto;
  padding: 18px;
  border: 1px dashed rgba(148, 163, 184, 0.36);
  border-radius: 16px;
  background: rgba(255,255,255,0.74);
}
.empty-active-courses__icon {
  font-size: 32px;
  color: var(--ds-ink-faint);
}
.empty-active-courses__text {
  font-size: 14px;
  color: var(--ds-ink-faint);
  font-weight: 500;
}
.empty-active-courses__hint {
  font-size: 12px;
  color: var(--ds-ink-faint);
}
.paid-date-hint { font-size: 11px; color: var(--ds-success); margin-top: 2px; white-space: nowrap; }

.action-dropdown-renew {
  color: var(--ds-primary-text) !important;
  font-weight: 600 !important;
}

/* ── Dark mode: status text on dark *-wash fills (base tokens are light-only; lift to AA) ── */
/* button.danger also lives in AtDialog, which teleports to body (outside .course-page) */
[data-theme="dark"] .course-page,
[data-theme="dark"] button.danger {
  --ds-success: #4ade80;
  --ds-warning: #fbbf24;
  --ds-danger: #f87171;
}
[data-theme="dark"] .date-chip.over-quota .chip-state {
  color: var(--ds-canvas-soft);
}

[data-theme="dark"] .course-page::before {
  background:
    radial-gradient(circle at 14% 18%, rgba(125, 211, 252, 0.16), transparent 28%),
    radial-gradient(circle at 88% 2%, rgba(245, 158, 11, 0.12), transparent 24%);
}
[data-theme="dark"] .table-card {
  border-color: var(--ds-hairline);
  background: linear-gradient(180deg, rgba(15,23,42,0.98), rgba(30,41,59,0.9));
}

[data-theme="dark"] .detail-item {
  background: rgba(15, 23, 42, 0.72);
  border-color: var(--ds-hairline);
}
[data-theme="dark"] .detail-panel,
[data-theme="dark"] .dates-panel {
  background: linear-gradient(180deg, rgba(15,23,42,0.98), rgba(30,41,59,0.9));
  border-color: var(--ds-hairline);
}
[data-theme="dark"] .empty-active-courses { background: rgba(15, 23, 42, 0.88); }
[data-theme="dark"] .empty-active-courses__inner { border-color: var(--ds-hairline); background: linear-gradient(180deg, rgba(15,23,42,0.98), rgba(30,41,59,0.9)); }
[data-theme="dark"] .empty-active-courses__icon { color: #475569; }
[data-theme="dark"] .empty-active-courses__text,
[data-theme="dark"] .empty-active-courses__hint { color: var(--ds-ink-faint); }
.cm-settings-footer { position: sticky; bottom: 0; margin-top: 16px; padding: 12px 0 4px; background: linear-gradient(180deg, transparent, var(--ds-canvas-soft) 28%); display: grid; gap: 10px; }
.cm-settings-footer__primary { display: flex; flex-wrap: wrap; gap: 8px; justify-content: flex-end; }
.cm-settings-more,
.cm-settings-danger { border: 1px solid var(--ds-hairline); border-radius: 8px; padding: 8px 10px; background: var(--ds-canvas); }
.cm-settings-danger { border-color: color-mix(in srgb, var(--ds-danger) 35%, white); }
.cm-settings-more summary,
.cm-settings-danger summary { cursor: pointer; font-size: 0.88rem; color: var(--ds-ink-mute); }
.cm-settings-danger summary { color: var(--ds-danger); }
.cm-settings-more button,
.cm-settings-danger button { margin-top: 8px; }
.cm-settings-danger .danger,
button.danger { border: 1px solid var(--ds-danger); background: var(--ds-canvas); color: var(--ds-danger); border-radius: 6px; padding: 4px 10px; cursor: pointer; }


/* Course workbench: reuse template tokens without changing other pages or domain state. */
.course-workbench { color: var(--ds-ink); font-size: inherit; }
.course-workbench__header { position: relative; z-index: 1; }
.course-workbench .course-header-card { display: grid; gap: 12px; padding: 20px; }
@media (max-width: 767px) { .course-workbench .course-header-card { padding: 16px; } }
.course-workbench .course-filter-primary,
.course-workbench .course-secondary-filters__fields {
  display: grid; grid-template-columns: minmax(0, 1fr) minmax(8rem, .45fr); gap: 1rem;
}
.course-workbench .filter-field { min-width: 0; }
.course-workbench .filter-field label { font-size: inherit; color: var(--ds-ink-secondary); white-space: normal; }
.course-workbench .filter-field input,
.course-workbench .filter-field select {
  width: 100%; min-width: 0; min-height: 3rem; box-sizing: border-box; font-size: inherit;
  border-radius: inherit; background: var(--ds-canvas-soft); color: var(--ds-ink);
}
.course-active-filters { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.course-active-filters :deep([data-slot="badge"]) { max-width: 100%; white-space: normal; overflow-wrap: anywhere; font-size: inherit; }
.course-workbench .course-filter-clear { margin: 0; min-height: 2.75rem; padding: .5rem .75rem; font-size: inherit; width: auto; flex: 0 0 auto; }
.course-secondary-filters > summary {
  display: flex; align-items: center; gap: .5rem; min-height: 2.75rem;
  width: fit-content; cursor: pointer; color: var(--ds-ink-secondary); font-size: inherit; font-weight: 600;
}
.course-secondary-filters__fields { padding-top: .5rem; }
.course-secondary-filters[open] > summary { margin-bottom: .25rem; }
.course-workbench .course-list-surface {
  padding: 0; border: 0; border-radius: 0; background: transparent; box-shadow: none;
}
.course-workbench .grouped-course-list .group-table-wrap:not(.student-billing-wrap) { max-height: none; overflow: visible; border-top: 0; }


.course-workbench .dates-row { margin-top: .75rem; min-width: 0; }
.course-workbench .dates-row .detail-panel { margin: 0; padding: 1rem; border-radius: inherit; font-size: inherit; }

.course-workbench .focus-mode-banner { flex-wrap: wrap; }
.focus-mode-filters { flex-basis: 100%; font-size: inherit; color: var(--ds-ink-secondary); }
.course-workbench button:focus-visible,
.course-workbench summary:focus-visible { outline: 3px solid var(--ds-primary); outline-offset: 3px; }
@media (max-width: 640px) {
  .course-workbench .course-filter-primary,
  .course-workbench .course-secondary-filters__fields { grid-template-columns: minmax(0, 1fr); gap: .75rem; }
}

/* The help is a header sibling (not inside the intro column), so opened it can take the whole header width. */
.course-workbench__help { align-self: center; margin-left: auto; min-width: 0; }
.course-workbench__help > summary { display: grid; place-items: center; min-height: 2.75rem; min-width: 2.75rem; border-radius: var(--ds-radius-pill); cursor: pointer; }
.course-help-label { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
.course-workbench__help[open] { flex: 0 0 100%; order: 3; margin-left: 0; }
.course-workbench__help[open] > summary { display: inline-flex; justify-content: flex-start; align-items: center; gap: .5rem; width: auto; min-width: 0; margin: 0 0 .5rem; padding-inline: 0 1rem; font-weight: 600; }
.course-workbench__help[open] > summary .course-help-label { position: static; width: auto; height: auto; overflow: visible; clip-path: none; }

.course-workbench .course-tools-menu__summary { min-height: 3rem; }

</style>
