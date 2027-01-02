<template>
  <div class="students-page" :class="pageShell">
    <PageHeader title="學生管理" data-guide="students-header" class="tw:rounded-3xl tw:p-4 tw:bg-[linear-gradient(160deg,color-mix(in_srgb,var(--ds-brand-sun)_14%,var(--ds-canvas)),var(--ds-canvas)_55%)]">
      <template #context>
        <span class="tw:max-md:hidden">管理「人」：學生資料、家長與聯絡方式。</span>
        <span class="tw:tabular-nums tw:md:ml-2">本分校 {{ studentsLoaded ? branchStudentTotal : '—' }} 人・目前列表 {{ studentsLoaded ? displayStudents.length : '—' }} 人</span>
      </template>
      <template #actions>
        <Button type="button" variant="outline" :class="[control.page, phoneAction]" aria-label="匯入名單（學生）" @click="openImportDialog"><FileUp :size="22" aria-hidden="true" />匯入名單</Button>
        <Button type="button" variant="outline" :class="[control.page, phoneAction]" aria-label="下載範例（學生名單匯入）" @click="downloadImportTemplate"><Download :size="22" aria-hidden="true" />下載範例</Button>
        <Button type="button" variant="outline" :class="[control.page, phoneAction]" @click="openIdentityModal"><Merge :size="22" aria-hidden="true" />跨分校身份</Button>
        <Button v-if="campusRenewCourses.length" type="button" variant="outline" :class="[control.page, phoneAction]" data-testid="campus-monthly-renew" @click="campusRenewOpen = true"><RefreshCw :size="22" aria-hidden="true" />整間月結續報</Button>
        <input
          ref="importInput"
          class="tw:sr-only"
          type="file"
          accept=".csv,.xlsx"
          tabindex="-1"
          aria-hidden="true"
          @change="importStudents"
        />
        <Button type="button" :class="[control.page, phoneAction]" @click="openAddStudent"><Plus :size="22" aria-hidden="true" />新增學生</Button>
      </template>
    </PageHeader>

    <div class="tw:flex tw:flex-col tw:gap-4">
      <div class="tw:flex tw:flex-wrap tw:items-end tw:gap-x-3 tw:gap-y-3" role="search" aria-label="學生篩選" data-guide="students-filters">
        <div class="tw:min-w-0 tw:flex-[2_1_16rem]">
          <label class="tw:mb-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary" for="students-name-filter">搜尋姓名或就讀學校</label>
          <div class="tw:relative">
            <Search class="tw:pointer-events-none tw:absolute tw:top-1/2 tw:left-3.5 tw:size-5 tw:-translate-y-1/2 tw:text-tpl-secondary" aria-hidden="true" />
            <input id="students-name-filter" v-model="filters.search" class="tw:h-12 tw:rounded-2xl tw:pl-11 tw:text-tpl-body" placeholder="輸入姓名、學校或課程編號…" @input="debouncedLoad" />
          </div>
        </div>
        <div class="tw:min-w-0 tw:flex-[1_1_9rem]">
          <label class="tw:mb-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary" for="students-grade-filter">年級</label>
          <select id="students-grade-filter" v-model="filters.grade" class="tw:h-12 tw:rounded-2xl tw:text-tpl-body" @change="loadStudents">
            <option value="">全部</option>
            <option v-for="g in GRADES" :key="g.value" :value="g.value">{{ g.label }}</option>
          </select>
        </div>
        <div class="tw:min-w-0 tw:flex-[1_1_9rem]">
          <label class="tw:mb-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary" for="students-status-filter">狀態</label>
          <select id="students-status-filter" v-model="filters.status" class="tw:h-12 tw:rounded-2xl tw:text-tpl-body" @change="loadStudents">
            <option value="active">在學中</option>
            <option value="">全部</option>
            <option value="graduated">已畢業</option>
            <option value="paused">暫停中</option>
            <option value="transferred">已轉校</option>
          </select>
        </div>
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
          <Button type="button" variant="outline" :class="control.page" @click="openGradePromotion"><GraduationCap :size="22" aria-hidden="true" />年級升級</Button>
          <Button type="button" variant="outline" :class="control.page" @click="showSchoolMerge = true"><Merge :size="22" aria-hidden="true" />學校整理</Button>
          <FilterChip :active="showHistoricalCourses" @click="toggleHistoricalCourses">顯示已結業/歷史課程</FilterChip>
        </div>
      </div>

      <div :class="[surface.card, 'tw:overflow-hidden']" data-testid="students-list-card">
      <!-- Bulk Action Toolbar (appears when students selected) -->
      <SelectionBar v-if="hasSelectedStudents" :announce="`已選 ${selectedStudentCount} 位`" data-testid="students-bulk-bar">
        已選 {{ selectedStudentCount }} 位
        <template #actions>
          <Button type="button" variant="ghost" :class="control.row" @click="clearSelectedStudents">清除勾選</Button>
          <Button type="button" variant="destructive" :class="control.row" @click="deleteSelectedStudents"><Trash2 :size="20" aria-hidden="true" />批量刪除</Button>
        </template>
      </SelectionBar>

      <!-- Student Table -->
      <div v-if="studentsLoading && !studentsLoaded" class="students-list-state students-list-state--loading" role="status" aria-live="polite" aria-busy="true">
        <div class="tw:flex tw:flex-col tw:gap-1 tw:px-4 tw:py-4">
          <strong class="tw:text-tpl-body tw:font-semibold">正在載入學生清單…</strong>
          <span :class="dataTable.sub">資料準備好後會顯示本分校學生。</span>
        </div>
        <div aria-hidden="true">
          <div v-for="n in 3" :key="n" class="tw:grid tw:min-h-[6em] tw:grid-cols-[1fr_auto] tw:items-center tw:gap-4 tw:border-t tw:border-border tw:px-4 tw:py-4 tw:md:max-lg:min-h-[11.5em] tw:lg:min-h-[4em] tw:lg:grid-cols-[2fr_1fr_1fr]">
            <div class="tw:flex tw:flex-col tw:gap-2">
              <Skeleton class="tw:h-5 tw:w-32 tw:motion-reduce:animate-none" />
              <Skeleton class="tw:h-4 tw:w-20 tw:motion-reduce:animate-none" />
            </div>
            <Skeleton class="tw:hidden tw:h-4 tw:w-24 tw:motion-reduce:animate-none tw:lg:block" />
            <Skeleton class="tw:h-11 tw:w-11 tw:justify-self-end tw:rounded-full tw:motion-reduce:animate-none" />
          </div>
        </div>
      </div>
      <Alert v-else-if="!displayStudents.length && studentsLoadError" tone="danger" title="學生清單暫時無法載入" class="students-list-state students-list-state--error tw:rounded-none tw:border-0 tw:p-5">
        <div class="tw:flex tw:flex-col tw:items-start tw:gap-3 tw:text-tpl-body">
          <span>{{ studentsLoadError }}</span>
          <Button type="button" variant="outline" :class="[control.row, 'students-list-state__action tw:text-foreground tw:transition-colors tw:motion-reduce:transition-none']" @click="loadStudents">重試</Button>
        </div>
      </Alert>
      <div v-else-if="displayStudents.length" class="table-scroll-wrap tw:@container tw:lg:overflow-x-auto" :aria-busy="studentsLoading ? 'true' : 'false'">
        <Alert v-if="studentsLoading || studentsLoadError" :tone="studentsLoadError ? 'danger' : 'info'" class="students-refresh-state tw:rounded-none tw:border-x-0 tw:border-t-0" :class="{ 'students-refresh-state--error': studentsLoadError }" role="status" aria-live="polite">
          <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3 tw:text-tpl-body">
            <span v-if="studentsLoadError" class="tw:min-w-0 tw:flex-1">更新失敗，仍顯示上次成功載入的學生資料。</span>
            <span v-else class="tw:min-w-0 tw:flex-1">正在更新學生清單…</span>
            <Button type="button" variant="outline" :class="[control.row, 'students-refresh-state__action tw:shrink-0 tw:text-foreground tw:transition-colors tw:motion-reduce:transition-none']" @click="loadStudents">重試</Button>
          </div>
        </Alert>
      <table data-guide="students-table" :class="[dataTable.table, dataTable.stackTable, 'tw:w-full tw:border-collapse']" aria-label="學生清單">
        <thead :class="dataTable.stackBody">
          <tr :class="['tw:max-lg:grid tw:max-lg:bg-muted tw:md:max-lg:px-4', gridCols]">
            <th scope="col" :class="[dataTable.head, col.select, 'tw:max-lg:col-start-1 tw:max-lg:h-11 tw:max-lg:self-center']">
              <Checkbox
                :model-value="allVisibleSelected ? true : hasSelectedStudents ? 'indeterminate' : false"
                :class="checkBox"
                aria-label="全選學生"
                data-testid="student-select-all"
                @update:model-value="(v) => toggleSelectAllStudents(v === true)"
              />
            </th>
            <th scope="col" :class="[dataTable.head, 'tw:w-8 tw:px-0 tw:max-lg:sr-only']"><span class="tw:sr-only">展開課程</span></th>
            <th scope="col" :class="[dataTable.head, 'tw:max-lg:col-start-2 tw:max-lg:col-span-3 tw:max-lg:h-11 tw:max-lg:self-center tw:max-lg:px-0']">姓名</th>
            <th scope="col" :class="[dataTable.head, 'tw:max-lg:sr-only']">年級</th>
            <th scope="col" :class="[dataTable.head, 'tw:max-lg:sr-only']">學校</th>
            <th scope="col" :class="[dataTable.head, 'tw:max-lg:sr-only tw:lg:@max-5xl:hidden']">家長</th>
            <th scope="col" :class="[dataTable.head, 'tw:max-lg:sr-only']">RFID</th>
            <th scope="col" :class="[dataTable.head, 'tw:max-lg:sr-only']">補習科目 / 堂數</th>
            <th scope="col" :class="[dataTable.head, 'tw:max-lg:sr-only']"><span class="tw:sr-only">操作</span></th>
          </tr>
        </thead>
        <tbody v-for="student in displayStudents" :key="student.id" :class="dataTable.stackBody" data-private-clicks>
          <!-- Student Row -->
          <tr
            data-testid="student-row"
            :class="[dataTable.stackRow, gridCols, 'tw:cursor-pointer tw:outline-none tw:focus-visible:outline-2 tw:focus-visible:-outline-offset-2 tw:focus-visible:outline-solid tw:focus-visible:outline-ring', isStudentSelected(student) ? 'tw:bg-[color-mix(in_srgb,var(--ds-primary-wash)_55%,transparent)] tw:hover:bg-[var(--ds-primary-wash)]' : expandedId === student.id ? 'tw:bg-muted' : 'tw:hover:bg-muted/60']"
            :data-student-id="student.id"
            :data-status="student.status || 'active'"
            tabindex="0"
            :data-expanded="expandedId === student.id"
            @click="toggleExpand(student, $event)"
            @keydown.enter.prevent="toggleExpand(student, $event)"
            @keydown.space.prevent="toggleExpand(student, $event)"
          >
            <td :class="[dataTable.cell, col.select, dataTable.stackCell, 'tw:max-lg:col-start-1 tw:max-lg:row-span-2 tw:max-lg:row-start-1 tw:max-lg:pt-0!']" @click.stop @keydown.stop>
              <Checkbox
                :model-value="isStudentSelected(student)"
                :disabled="!getLaravelStudentId(student)"
                :class="checkBox"
                :aria-label="`選取 ${student.name}`"
                data-testid="student-select"
                @update:model-value="(v) => toggleStudentSelection(student, v === true)"
              />
            </td>
            <td :class="[dataTable.cell, 'tw:w-8 tw:px-0 tw:text-center', dataTable.stackCell, 'tw:max-md:col-start-4 tw:max-md:row-start-1 tw:md:max-lg:hidden!']" @keydown.stop>
              <!-- Phone: the row's expand control is a real button (name + aria-expanded); the row tap still does the toggling. From 1024 the 課程/購課 button is the control and the arrow is only a cue. -->
              <button
                type="button"
                data-testid="student-row-toggle"
                class="tw:inline-flex tw:size-11 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:bg-transparent tw:p-0 tw:text-tpl-secondary tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:lg:hidden"
                :aria-expanded="expandedId === student.id"
                :aria-controls="`student-course-detail-${student.id}`"
                :aria-label="`${expandedId === student.id ? '收合' : '展開'}課程：${student.name}`"
              >
                <ChevronDown :class="['tw:size-5 tw:transition-transform', { 'tw:rotate-180': expandedId === student.id }]" :stroke-width="2" aria-hidden="true" />
              </button>
              <ChevronDown :class="['tw:mx-auto tw:size-5 tw:text-tpl-secondary tw:transition-transform tw:max-lg:hidden', { 'tw:rotate-180': expandedId === student.id }]" :stroke-width="2" aria-hidden="true" />
            </td>
            <td :class="[dataTable.name, dataTable.stackCell, 'tw:max-lg:whitespace-normal tw:max-lg:col-start-2 tw:max-lg:row-start-1 tw:max-md:pt-1.5 tw:md:max-lg:col-span-3']">
              <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1" data-testid="student-name-cell">
                <span class="tw:whitespace-nowrap">{{ student.name }}</span>
                <span v-if="student.notes" class="tw:inline-flex tw:cursor-help tw:text-tpl-secondary" role="img" :aria-label="`備註：${student.notes}`" :title="student.notes"><StickyNote class="tw:size-4" :stroke-width="2" /></span>
                <StatusBadge v-if="student.status && student.status !== 'active'" :tone="student.status === 'paused' ? 'warning' : 'neutral'" data-testid="student-status-badge">{{ studentStatusLabel(student.status) }}</StatusBadge>
              </div>
              <LineBindingEntry v-if="isDirectorRole(userRole)" class="tw:mt-1" :bound="typeof student.line_bound === 'boolean' ? student.line_bound : null" :can-issue="student.can_issue_pairing_code === true && Number(student.branch_id) === Number(branchId)" :name="student.name" @issue="openPairing(student)" />
              <span :class="[dataTable.sub, dataTable.phoneOnly]">{{ [getGradeLabel(student.grade), student.school].filter(Boolean).join('・') || '—' }}</span>
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell, 'tw:lg:min-w-32 tw:max-md:hidden! tw:md:max-lg:col-start-2 tw:md:max-lg:row-start-2']">
              <span :class="dataTable.stackLabel">年級</span>{{ getGradeLabel(student.grade) || '—' }}
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell, 'tw:lg:min-w-28 tw:max-md:hidden! tw:md:max-lg:col-start-3 tw:md:max-lg:row-start-2']">
              <span :class="dataTable.stackLabel">學校</span>{{ student.school || '—' }}
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell, 'tw:whitespace-nowrap tw:lg:@max-5xl:hidden tw:max-md:hidden! tw:md:max-lg:col-start-4 tw:md:max-lg:row-start-2']">
              <span :class="dataTable.stackLabel">家長</span>{{ student.parent_name || '—' }}
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell, 'tw:max-md:hidden! tw:md:max-lg:col-start-5 tw:md:max-lg:row-start-2']" @click.stop>
              <span :class="dataTable.stackLabel">RFID</span>
              <span v-if="student.rfid" class="tw:whitespace-nowrap tw:tabular-nums">{{ student.rfid }}</span>
              <span v-else class="tw:whitespace-nowrap tw:text-tpl-secondary">未綁定</span>
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell, 'tw:max-md:col-span-3 tw:max-md:col-start-2 tw:max-md:row-start-2 tw:md:max-lg:col-span-4 tw:md:max-lg:col-start-2 tw:md:max-lg:row-start-3']">
              <div v-if="getStudentCourses(student.id).length > 0" class="tw:flex tw:flex-wrap tw:gap-1.5">
                <span
                  v-for="course in getStudentRowChipCourses(student.id)"
                  :key="course.id"
                  data-testid="student-subject-chip"
                  :data-tone="isSessionPaymentLow(course) ? 'danger' : 'info'"
                  :class="[chipBase, 'tw:max-w-full', isSessionPaymentLow(course) ? toneBadge.danger : 'tw:bg-[var(--ds-info-wash)] tw:text-[var(--ds-info)]']"
                >
                  <span class="tw:min-w-0 tw:whitespace-normal tw:wrap-anywhere">{{ getStudentCourseSubjectDisplayLabel(course) }}</span>
                  <strong class="tw:font-bold tw:tabular-nums">{{ courseBadgeSessionLabel(course) }}</strong>
                  <span v-if="isSessionPaymentLow(course)" class="tw:sr-only">（即將用完）</span>
                </span>
                <span
                  v-if="getStudentRowHistoryCount(student.id) > 0"
                  :class="[chipBase, 'tw:text-tpl-secondary tw:shadow-[inset_0_0_0_1px_var(--ds-hairline)]']"
                  data-testid="history-chip"
                  title="已結算或已完課的歷史合約，展開後在課程安排查看"
                >+{{ getStudentRowHistoryCount(student.id) }} 歷史</span>
              </div>
              <span v-else class="tw:text-tpl-caption tw:text-tpl-secondary">尚未設定</span>
            </td>
            <td :class="[dataTable.cell, dataTable.stackCell, 'tw:py-1 tw:pr-4 tw:pl-0 tw:md:pr-5 tw:max-lg:row-start-1 tw:max-lg:justify-self-end tw:md:max-lg:col-start-5 tw:max-md:col-start-3']" @click.stop @keydown.stop>
              <div class="tw:flex tw:items-center tw:justify-end tw:gap-1">
                <button
                  type="button"
                  data-testid="student-course-disclosure"
                  :class="[rowAction.secondary, 'tw:aria-expanded:bg-muted tw:max-md:hidden']"
                  :aria-expanded="expandedId === student.id"
                  :aria-controls="`student-course-detail-${student.id}`"
                  :title="expandedId === student.id ? '收合課程與續課明細' : '展開課程、排課與購課詳情'"
                  @click="toggleExpand(student, $event)"
                >{{ expandedId === student.id ? '收合' : '課程/購課' }}</button>
                <ActionMenu :groups="studentMenuGroups" :label="`更多操作：${student.name}`" :trigger-class="rowAction.menu" @select="(id) => runStudentMenu(id, student)" />
              </div>
            </td>
          </tr>

          <!-- Expanded Course Detail -->
          <tr v-if="expandedId === student.id" :id="`student-course-detail-${student.id}`" class="course-detail-row tw:max-lg:block">
            <td colspan="10" class="tw:max-lg:block tw:p-0! tw:bg-[var(--ds-canvas-soft)]!">
              <div class="course-panel tw:box-border tw:min-w-0 tw:space-y-3 tw:px-4 tw:py-5 tw:md:px-6 tw:max-md:max-w-[calc(100vw-2rem)]">
                <div class="course-panel-header tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                  <h3 class="tw:m-0 tw:flex tw:min-w-0 tw:items-center tw:gap-2 tw:text-tpl-list tw:font-semibold tw:text-foreground">
                    <BookOpen class="tw:size-5 tw:shrink-0" aria-hidden="true" />
                    {{ student.name }} 的課程安排
                  </h3>
                  <div class="course-panel-header__actions tw:flex tw:flex-wrap tw:gap-2" data-testid="course-panel-actions">
                    <Button v-if="getRenewableMonthlyCourses(student.id).length" type="button" variant="outline" :class="[control.row, 'tw:text-foreground']" data-testid="batch-monthly-renew" @click="openBatchRenew(student)">
                      <RefreshCw class="tw:size-5" aria-hidden="true" />
                      月結續報下月（{{ getRenewableMonthlyCourses(student.id).length }} 科）
                    </Button>
                    <Button type="button" :class="[control.row, 'tw:text-primary-foreground']" @click="openAddCourse(student)">
                      <Plus class="tw:size-5" aria-hidden="true" />
                      新增課程
                    </Button>
                  </div>
                </div>
                <div class="student-note-line tw:flex tw:items-start tw:gap-1 tw:text-tpl-body tw:text-tpl-secondary">
                  <span class="tw:shrink-0 tw:font-semibold">學生備註：</span>
                  <span class="tw:min-w-0 tw:whitespace-pre-wrap tw:wrap-anywhere">{{ student.notes || '無' }}</span>
                </div>

                <div v-if="getStudentCourses(student.id).length === 0" class="tw:py-3 tw:text-tpl-body tw:text-tpl-secondary">
                  {{ showHistoricalCourses ? '尚未建立課程，請點擊「+ 新增課程」開始設定' : '目前沒有進行中的課程（可切換「顯示已結業/歷史課程」查看歷史資料）' }}
                </div>

                <template v-else>
                <!-- Phase 2A: make the record answer count / attention / next action before
                     exposing one course's full detail. Existing course and payment handlers
                     remain on the focused card and are not changed. -->
                <div v-if="getActiveStudentCourses(student.id).length > 0" class="student-course-workspace tw:grid tw:gap-3" data-testid="student-course-workspace">
                  <section class="student-course-overview tw:min-w-0" aria-labelledby="student-course-overview-title">
                    <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-2">
                      <div>
                        <h4 id="student-course-overview-title" class="tw:m-0 tw:text-tpl-list tw:font-semibold tw:text-foreground">課程總覽</h4>
                        <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">先看需要處理的課程</p>
                      </div>
                      <span class="tw:text-tpl-caption tw:text-tpl-secondary">快速定位合約，逐筆核對日期</span>
                    </div>
                    <StatStrip class="tw:mt-3 tw:rounded-none tw:border-x-0 tw:shadow-none" aria-label="課程摘要">
                      <StatItem label="進行中" :value="getActiveStudentCourses(student.id).filter(isActiveCourse).length" data-testid="course-overview-metric" data-metric="active" />
                      <StatItem label="需要處理" :value="getStudentCourseAttentionCount(student.id)" :tone="getStudentCourseAttentionCount(student.id) > 0 ? 'warning' : 'neutral'" data-testid="course-overview-metric" data-metric="attention" />
                      <StatItem label="歷史" :value="getStudentHistoryCourseCount(student.id)" class="tw:max-lg:col-span-2" data-testid="course-overview-metric" data-metric="history" />
                    </StatStrip>
                    <section v-for="pool in sharedPackageSummaries(getActiveStudentCourses(student.id))" :key="`pool-${pool.id}`" class="student-package-summary tw:mt-3 tw:border-b tw:border-border tw:pb-3" :aria-label="`${pool.name}共用堂數`">
                      <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-2"><strong :class="factRow.value">{{ pool.name }}</strong><span :class="factRow.sub">成員課程共用同一堂數池</span></div>
                      <dl class="tw:mb-0 tw:mt-3 tw:grid tw:grid-cols-1 tw:gap-2 tw:sm:grid-cols-3 tw:sm:gap-3">
                        <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-4 tw:sm:block"><dt :class="factRow.label">方案總堂數</dt><dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']" data-testid="package-total">{{ pool.total ?? '待確認' }}</dd></div>
                        <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-4 tw:sm:block"><dt :class="factRow.label">方案已使用</dt><dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']" data-testid="package-used">{{ pool.used ?? '待確認' }}</dd></div>
                        <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-4 tw:sm:block"><dt :class="factRow.label">方案剩餘堂數</dt><dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']" data-testid="package-remaining">{{ pool.remaining ?? '待確認' }}</dd></div>
                      </dl>
                      <p v-if="poolOverusedSessions(pool) > 0" class="tw:m-0 tw:mt-2 tw:rounded-xl tw:border tw:border-solid tw:border-[var(--ds-warning-border)] tw:bg-[var(--ds-warning-wash)] tw:px-3 tw:py-2 tw:text-tpl-body tw:text-[var(--ds-warning-text)]" data-testid="package-overused">
                        已使用超出方案 {{ poolOverusedSessions(pool) }} 堂。請核對點名與扣堂紀錄；確實超上請安排續約。
                      </p>
                    </section>
                    <div class="student-course-picker tw:mt-3 tw:divide-y tw:divide-border tw:border-y tw:border-border" role="list" aria-label="目前課程">
                      <div
                        v-for="course in getActiveStudentCourses(student.id)"
                        :key="`picker-${course.id}`"
                        class="student-course-picker__item tw:min-w-0"
                        :class="{ 'student-course-picker__item--selected': getFocusedStudentCourse(student.id)?.id === course.id, 'student-course-picker__item--attention': isCourseNeedsAttention(course) }"
                        :data-course-id="course.id"
                        data-testid="course-picker-item"
                        role="listitem"
                      >
                        <button
                          type="button"
                          class="student-course-picker__button tw:grid tw:min-h-11 tw:w-full tw:grid-cols-[minmax(0,1fr)_auto] tw:items-center tw:gap-x-3 tw:gap-y-1 tw:border-0 tw:border-l tw:border-solid tw:px-3 tw:py-3 tw:text-left tw:text-foreground tw:focus-visible:outline-2 tw:focus-visible:-outline-offset-2 tw:focus-visible:outline-solid tw:focus-visible:outline-ring"
                          :class="getFocusedStudentCourse(student.id)?.id === course.id ? 'tw:border-l-primary tw:bg-[var(--ds-primary-wash)]' : isCourseNeedsAttention(course) ? 'tw:border-l-[var(--ds-warning)] tw:bg-transparent tw:hover:bg-muted' : 'tw:border-l-transparent tw:bg-transparent tw:hover:bg-muted'"
                          :aria-pressed="getFocusedStudentCourse(student.id)?.id === course.id"
                          @click.stop="selectStudentCourse(student.id, course.id, $event)"
                        >
                          <span :class="['student-course-picker__subject', factRow.value, 'tw:min-w-0 tw:wrap-anywhere']">{{ getStudentCourseSubjectDisplayLabel(course) }}</span>
                          <span class="student-course-picker__status tw:col-start-1 tw:text-tpl-caption tw:font-semibold" :class="isCourseNeedsAttention(course) ? toneText.warning : 'tw:text-tpl-secondary'">{{ getCourseAttentionLabel(course) }}</span>
                          <span :class="['student-course-picker__detail', factRow.sub, 'tw:col-start-1 tw:tabular-nums']">{{ getCourseProgressSummary(course) }}</span>
                          <ChevronRight class="tw:col-start-2 tw:row-span-3 tw:row-start-1 tw:size-5 tw:text-tpl-secondary" aria-hidden="true" />
                        </button>
                      </div>
                    </div>
                  </section>

                  <!-- Active courses: task-first card keeps the next action visible without
                       changing any existing course or payment handlers. -->
                  <section class="student-course-detail tw:grid tw:gap-2.5" aria-labelledby="student-course-detail-title">
                    <div class="student-course-detail__heading tw:flex tw:items-baseline tw:justify-between tw:gap-4 tw:max-md:flex-col tw:max-md:items-start tw:max-md:gap-1">
                      <div>
                        <h4 id="student-course-detail-title" class="tw:m-0 tw:text-tpl-list tw:font-semibold tw:text-foreground">目前課程工作區</h4>
                        <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">逐筆核對合約與上課日期</p>
                      </div>
                      <div class="student-course-detail__tools tw:flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-x-3 tw:gap-y-2 tw:max-md:flex-col tw:max-md:items-start">
                        <span class="student-course-detail__hint tw:text-right tw:text-tpl-caption tw:text-tpl-secondary tw:max-md:text-left">在上方點哪一科，這裡就顯示哪一科</span>
                        <button
                          v-if="hasExpandableStudentCourseDates(student.id)"
                          type="button"
                          class="student-course-detail__bulk-toggle tw:gap-1" :class="rowAction.secondary"
                          :aria-label="areAllStudentCourseDatesExpanded(student.id) ? '全部收合上課日期' : '全部展開上課日期'"
                          @click.stop="toggleAllStudentCourseDates(student.id)"
                        >
                          <span class="material-symbols-outlined tw:text-[1.25em]" aria-hidden="true">{{ areAllStudentCourseDatesExpanded(student.id) ? 'unfold_less' : 'unfold_more' }}</span>
                          {{ areAllStudentCourseDatesExpanded(student.id) ? '全部收合上課日期' : '全部展開上課日期' }}
                        </button>
                      </div>
                    </div>
                    <div class="student-course-cards tw:grid tw:border-0 tw:border-t tw:border-solid tw:border-border" data-testid="student-course-cards">
                  <template v-for="course in getWorkspaceStudentCourses(student.id)" :key="course.id">
                  <article
                    class="student-course-card tw:border-0 tw:border-b tw:border-solid tw:border-border tw:bg-background tw:p-4"
                    :class="{ 'student-course-card--attention': isCourseNeedsAttention(course) }"
                    :data-course-id="course.id"
                  >
                    <header class="student-course-card__header tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-x-4 tw:gap-y-3">
                      <div class="student-course-card__identity tw:min-w-0">
                        <h5 class="tw:m-0 tw:text-tpl-list tw:font-semibold tw:text-foreground tw:[overflow-wrap:anywhere]">{{ getStudentCourseSubjectDisplayLabel(course) }}</h5>
                        <div class="student-course-card__badges tw:mt-1.5 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                          <span v-if="classTypeLabel(course.class_type)" class="tw:text-tpl-caption tw:text-tpl-secondary" data-testid="course-class-type">{{ classTypeLabel(course.class_type) }}</span>
                          <StatusBadge v-if="isPackageMember(course)" tone="neutral" :title="course.PackageName || '多科方案'">方案</StatusBadge>
                          <StatusBadge v-if="course.status === 'inactive'" tone="warning">已暫停</StatusBadge>
                          <StatusBadge v-else-if="isSessionPaymentLow(course)" tone="danger">即將用完</StatusBadge>
                        </div>
                      </div>
                      <button
                        type="button"
                        :class="['student-course-card__primary', getCoursePrimaryAction(course).tone === 'warning' ? rowAction.warning : rowAction.primary, 'tw:max-md:w-full tw:gap-1.5']"
                        :data-tone="getCoursePrimaryAction(course).tone === 'warning' ? 'warning' : 'default'"
                        @click="openCoursePrimaryAction(course, student.name)"
                      >
                        <span class="material-symbols-outlined tw:text-[1.25em]" aria-hidden="true">{{ getCoursePrimaryAction(course).icon }}</span>
                        {{ getCoursePrimaryAction(course).label }}
                      </button>
                    </header>

                    <section class="student-course-dates tw:mt-4 tw:border-0 tw:border-t tw:border-solid tw:border-border tw:pt-3.5" :aria-labelledby="`student-course-dates-${student.id}-${course.id}`">
                      <div class="student-course-dates__header tw:flex tw:items-center tw:justify-between tw:gap-3">
                        <div>
                          <span :class="factRow.label">上課日期</span>
                          <strong :class="[factRow.value, 'tw:tabular-nums']" :id="`student-course-dates-${student.id}-${course.id}`">{{ studentCourseDateSummary(course) }}</strong>
                        </div>
                        <button
                          v-if="studentCourseSessionPreview(student.id, course).overflow > 0"
                          type="button"
                          :class="['student-course-dates__toggle', rowAction.secondary, 'tw:gap-1']"
                          :aria-expanded="isStudentCourseDatesExpanded(student.id, course)"
                          @click.stop="toggleStudentCourseDates(student.id, course)"
                        >
                          <span class="material-symbols-outlined tw:text-[1.25em]" aria-hidden="true">{{ isStudentCourseDatesExpanded(student.id, course) ? 'expand_less' : 'expand_more' }}</span>
                          {{ isStudentCourseDatesExpanded(student.id, course) ? '收合日期' : `再顯示 ${studentCourseSessionPreview(student.id, course).overflow} 堂` }}
                        </button>
                      </div>
                      <div v-if="isStudentCourseSessionsLoading(student.id)" :class="['student-course-dates__state', DATES_STATE, DATES_QUIET]" role="status">上課日期載入中…</div>
                      <div v-else-if="studentCourseSessionsLoadError(student.id)" :class="['student-course-dates__state student-course-dates__state--error', DATES_STATE, toneText.danger]" role="alert">
                        <span>上課日期暫時無法載入。</span>
                        <button type="button" :class="rowAction.secondary" @click.stop="retryLoadStudentCourseSessions(student.id)">重試</button>
                      </div>
                      <ol v-else-if="studentCourseSessionPreview(student.id, course).total > 0" class="student-course-dates__list tw:m-0 tw:mt-2.5 tw:grid tw:list-none tw:gap-1.5 tw:p-0">
                        <StudentCourseSessionRow
                          v-for="session in studentCourseSessionPreview(student.id, course).visible"
                          :key="studentCourseSessionRowKey(session, course.id)"
                          :session="session"
                          :course-label="getStudentCourseSubjectDisplayLabel(course)"
                          :can-open="canOpenCourseSessions"
                          @open="openStudentCourseSession(course, $event)"
                        />
                      </ol>
                      <div v-else :class="['student-course-dates__state', DATES_STATE, DATES_QUIET]">目前沒有可顯示的上課日期。</div>
                    </section>

                    <div
                      class="student-course-card__next-step tw:mt-4 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:items-start tw:gap-2.5 tw:rounded-xl tw:px-3 tw:py-2.5"
                      :class="isCourseNeedsAttention(course) ? 'student-course-card__next-step--attention tw:bg-[var(--ds-warning-wash)]' : 'tw:bg-muted'"
                      role="note"
                    >
                      <span :class="['material-symbols-outlined tw:mt-0.5 tw:text-[1.4em]', isCourseNeedsAttention(course) ? toneText.warning : 'tw:text-tpl-secondary']" aria-hidden="true">{{ getCoursePrimaryAction(course).icon }}</span>
                      <div>
                        <span class="tw:block tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">現在先處理</span>
                        <strong :class="[factRow.value, 'tw:block']">{{ getCoursePrimaryAction(course).title }}</strong>
                        <p class="tw:m-0 tw:mt-0.5 tw:text-tpl-caption tw:text-tpl-secondary">{{ getCoursePrimaryAction(course).description }}</p>
                      </div>
                    </div>

                    <section v-if="courseProgress(course)" class="student-course-card__progress tw:mt-4" aria-label="課程堂數進度">
                      <div class="student-course-card__progress-head tw:flex tw:items-baseline tw:justify-between tw:gap-3">
                        <span class="tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">課程進度</span>
                        <strong :class="[factRow.value, 'tw:tabular-nums']">{{ courseProgress(course).remaining }} / {{ courseProgress(course).total }} 堂剩餘</strong>
                      </div>
                      <!-- Same look as components/ui/progress; kept a native element so the track's role and values stay literal in this file. -->
                      <div
                        class="student-course-card__progress-track tw:mt-2 tw:h-2 tw:w-full tw:overflow-hidden tw:rounded-full tw:bg-primary/20"
                        role="progressbar"
                        :aria-valuemin="0"
                        :aria-valuemax="courseProgress(course).total"
                        :aria-valuenow="courseProgress(course).used"
                        :aria-label="`已使用 ${courseProgress(course).used} 堂，共 ${courseProgress(course).total} 堂`"
                      >
                        <span :class="['student-course-card__progress-fill tw:block tw:h-full tw:rounded-full tw:transition-[width]', isCourseNeedsAttention(course) ? 'tw:bg-[var(--ds-warning)]' : 'tw:bg-primary']" :style="{ width: `${courseProgress(course).percent}%` }"></span>
                      </div>
                      <span class="student-course-card__progress-caption tw:mt-1.5 tw:block tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">已使用 {{ courseProgress(course).used }} 堂<span v-if="isPackageMember(course)"> · 方案共用堂數</span></span>
                    </section>
                    <div v-else-if="isPackageMember(course)" :class="['student-course-card__progress-empty', CARD_NOTE, toneText.warning]" role="note">
                      本課程使用共用方案；堂數請見上方方案摘要，上課日期見本課程明細。
                    </div>
                    <div v-else-if="String(course.payment_type || '').toLowerCase() === 'session'" :class="['student-course-card__progress-empty', CARD_NOTE, toneText.warning]" role="status">
                      堂數未設定，請編輯課程確認。
                    </div>
                    <div v-else :class="['student-course-card__cadence', CARD_NOTE, 'tw:text-tpl-secondary']">
                      <span class="material-symbols-outlined tw:text-[1.4em]" aria-hidden="true">event_repeat</span>
                      <strong>月結</strong>
                      <span v-if="course.settlement_day">每月{{ course.settlement_day }}號結算</span>
                      <span v-if="parseCourseNumber(course.monthly_sessions) != null && parseCourseNumber(course.monthly_sessions) > 0">每月 {{ parseCourseNumber(course.monthly_sessions) }} 堂</span>
                    </div>

                    <dl class="student-course-card__meta tw:m-0 tw:mt-4 tw:grid tw:grid-cols-2 tw:gap-x-4 tw:gap-y-3 tw:border-t tw:border-border tw:pt-4">
                      <div class="tw:min-w-0">
                        <dt :class="factRow.label">老師</dt>
                        <dd :class="[factRow.value, 'tw:m-0 tw:wrap-anywhere']">{{ course.teacher_name || '待指派' }}</dd>
                      </div>
                      <div class="tw:min-w-0">
                        <dt :class="factRow.label">上課時段</dt>
                        <dd :class="[factRow.value, 'tw:m-0 tw:wrap-anywhere']">
                          <span v-if="scheduleDisplayLines(course).length > 0">{{ scheduleDisplayLines(course).join('、') }}</span>
                          <span v-else-if="course.days_of_week && course.days_of_week.length">{{ scheduleDisplay(course) }}</span>
                          <span v-else-if="course.day_of_week">{{ dayLabel(course.day_of_week) }} {{ scheduleTimeRange(course) }}</span>
                          <span v-else class="hint">未排定</span>
                        </dd>
                      </div>
                      <div class="tw:min-w-0">
                        <dt :class="factRow.label">地點</dt>
                        <dd :class="[factRow.value, 'tw:m-0 tw:wrap-anywhere']">{{ [course.branch_name, course.room_name].filter(Boolean).join(' － ') || '尚未指定' }}</dd>
                      </div>
                      <div class="tw:min-w-0">
                        <dt :class="factRow.label">費用</dt>
                        <dd class="tw:m-0">
                          <span :class="dataTable.amount">{{ unitPriceDisplay(course) }}</span>
                          <span :class="factRow.sub">{{ course.duration_hours }} 小時</span>
                        </dd>
                      </div>
                      <div class="tw:min-w-0">
                        <dt :class="factRow.label">付款</dt>
                        <dd class="tw:m-0">
                          <StatusBadge data-testid="course-payment-badge" :tone="coursePaymentStatusTone(course)" :title="paymentStatusHelpTitle(course)" class="tw:max-w-full tw:whitespace-normal">
                            <template v-if="paymentChipIsShort(course)"><span aria-hidden="true">{{ paymentStatusChipText(course) }}</span><span class="tw:sr-only">{{ paymentStatusButtonLabel(course) }}</span></template>
                            <template v-else>{{ paymentStatusChipText(course) }}</template>
                          </StatusBadge>
                          <span v-if="isTutoringBillingAnomaly(course)" class="payment-anomaly-hint tw:ml-1.5 tw:inline-block tw:text-tpl-caption tw:font-bold" :class="toneText.danger" role="alert">帳務資料需修正</span>
                          <span v-if="course.last_paid_at" :class="[factRow.sub, 'tw:tabular-nums']">{{ course.last_paid_at }}</span>
                        </dd>
                      </div>
                    </dl>

                    <div v-if="courseMemo(course) || coursePaymentSummary(course)" class="student-course-card__context tw:mt-4 tw:grid tw:gap-2 tw:border-t tw:border-border tw:pt-3 tw:text-tpl-caption tw:text-tpl-secondary" role="note">
                      <div v-if="courseMemo(course)" class="tw:wrap-anywhere"><strong class="tw:mr-2">備註</strong>{{ courseMemo(course) }}</div>
                      <div v-if="coursePaymentSummary(course)" class="tw:wrap-anywhere"><strong class="tw:mr-2">最近繳費：</strong>{{ formatPaymentSummary(course.latest_payment_summary) }}</div>
                    </div>

                    <details class="student-course-card__actions tw:mt-3.5 tw:border-0 tw:border-t tw:border-solid tw:border-border tw:pt-2.5">
                      <summary :class="[rowAction.secondary, 'tw:gap-1.5']">更多操作 <ChevronDown class="tw:size-4" aria-hidden="true" /></summary>
                      <div class="student-course-card__actions-body tw:flex tw:flex-wrap tw:gap-2 tw:pt-2.5">
                        <StatusBadge class="payment-status-badge tw:max-w-full tw:whitespace-normal" :tone="coursePaymentStatusTone(course)" role="status" :title="paymentStatusHelpTitle(course)" :aria-label="paymentStatusButtonLabel(course)">{{ paymentStatusChipText(course) }}</StatusBadge>
                        <span v-if="isTutoringBillingAnomaly(course)" class="payment-anomaly-hint tw:ml-1.5 tw:inline-block tw:text-tpl-caption tw:font-bold" :class="toneText.danger" role="alert">帳務資料需由主任檢查，暫不提供付款操作。</span>
                        <button v-if="getCoursePrimaryAction(course).key !== 'payment' && shouldShowPaymentAction(course)" type="button" :class="[rowAction.secondary, 'tw:max-w-full tw:max-md:shrink tw:max-md:flex-[1_1_calc(50%-0.5rem)] tw:max-md:whitespace-normal tw:max-md:h-auto tw:max-md:min-h-11 tw:max-md:py-2']" @click="goToTuitionBilling(course)">{{ paymentNextActionLabel(course) }}</button>
                        <button v-if="getCoursePrimaryAction(course).key !== 'renew'" type="button" :class="[rowAction.secondary, 'tw:max-w-full tw:max-md:shrink tw:max-md:flex-[1_1_calc(50%-0.5rem)] tw:max-md:whitespace-normal tw:max-md:h-auto tw:max-md:min-h-11 tw:max-md:py-2']" @click="openAddSessionsForCourse(course)">{{ isTutoringCourse(course) ? '延續輔導課（不收費）' : isTrialCourse(course) ? '轉為正式課程' : course.payment_type === 'monthly' ? '結算 / 續約下月' : RENEW_LESSONS_LABEL }}</button>
                        <button v-if="course.payment_type === 'monthly'" type="button" :class="[rowAction.secondary, 'tw:max-w-full tw:max-md:shrink tw:max-md:flex-[1_1_calc(50%-0.5rem)] tw:max-md:whitespace-normal tw:max-md:h-auto tw:max-md:min-h-11 tw:max-md:py-2']" title="打開這位學生的帳務" @click="openTuitionLedger(course)">學生帳務</button>
                        <button type="button" :class="[rowAction.secondary, 'tw:max-w-full tw:max-md:shrink tw:max-md:flex-[1_1_calc(50%-0.5rem)] tw:max-md:whitespace-normal tw:max-md:h-auto tw:max-md:min-h-11 tw:max-md:py-2']" title="這位學生所有課程中還沒寫內容的評量（含已核准但空白的）" data-testid="student-unfilled-evaluations" @click="$emit('navigate', studentUnfilledNav(student, getStudentAllCourses(student.id)))">待補評量</button>
                        <button v-if="getCoursePrimaryAction(course).key !== 'edit'" type="button" :class="[rowAction.secondary, 'tw:max-w-full tw:max-md:shrink tw:max-md:flex-[1_1_calc(50%-0.5rem)] tw:max-md:whitespace-normal tw:max-md:h-auto tw:max-md:min-h-11 tw:max-md:py-2']" @click="editCourse(course)">編輯課程</button>
                        <button v-if="canCloseCourse(course)" type="button" :class="[rowAction.warning, 'tw:max-w-full tw:max-md:shrink tw:max-md:flex-[1_1_calc(50%-0.5rem)] tw:max-md:whitespace-normal tw:max-md:h-auto tw:max-md:min-h-11 tw:max-md:py-2']" @click="closeCourseNoRenew(course, student.name)">結案</button>
                        <button type="button" :class="[rowAction.dangerWrap, 'tw:max-w-full tw:max-md:shrink tw:max-md:flex-[1_1_calc(50%-0.5rem)] tw:max-md:whitespace-normal tw:max-md:h-auto tw:max-md:min-h-11 tw:max-md:py-2']" @click="deleteCourse(course)">刪除</button>
                      </div>
                    </details>
                  </article>
                  </template>
                    </div>
                  </section>
                </div>
                <p v-else-if="getHistoryStudentCourses(student.id).length > 0" class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:py-3 tw:text-tpl-body tw:text-tpl-secondary">
                  <BookOpen class="tw:size-5 tw:shrink-0" aria-hidden="true" />
                  目前沒有進行中的課程
                </p>

                <CollapsibleGroup
                  v-if="getHistoryStudentCourses(student.id).length > 0"
                  class="tw:border-t tw:border-border"
                  toggle-class="sl-history-toggle"
                  :expanded="expandedHistoryCourses.has(student.id)"
                  :controls="`student-history-${student.id}`"
                  @toggle="toggleHistoryCourses(student.id)"
                >
                  <template #title>歷史課程</template>
                  <template #meta>{{ getHistoryStudentCourses(student.id).length }} 筆</template>
                  <div :id="`student-history-${student.id}`">
                    <div v-if="expandedHistoryCourses.has(student.id)" class="sl-history-body tw:divide-y tw:divide-border">
                      <article v-for="hc in getHistoryStudentCourses(student.id)" :key="hc.id" class="sl-history-card tw:min-w-0 tw:px-1 tw:py-4 tw:sm:px-4">
                        <div class="tw:mb-3 tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-1.5">
                          <h4 class="tw:m-0 tw:text-tpl-list tw:font-semibold tw:text-foreground tw:wrap-anywhere">{{ getStudentCourseSubjectDisplayLabel(hc) }}</h4>
                          <span :class="dataTable.sub">{{ classTypeLabel(hc.class_type) }}</span>
                          <StatusBadge v-if="isPackageMember(hc)" tone="neutral" :title="hc.PackageName || '多科方案'">方案</StatusBadge>
                          <StatusBadge v-if="effectiveClosedReason(hc) === 'settled_pending' && closedPaymentState(hc) === 'pending'" tone="danger">{{ ENDED_PENDING_LABEL }}</StatusBadge>
                          <StatusBadge v-else-if="closedPaymentState(hc) === 'review'" tone="warning" :title="reviewReasonText(hc) || undefined">{{ ENDED_REVIEW_LABEL }}</StatusBadge>
                          <StatusBadge v-else-if="effectiveClosedReason(hc) === 'waived'" tone="success">{{ WAIVED_LABEL }}</StatusBadge>
                          <StatusBadge v-else-if="effectiveClosedReason(hc) === 'settled' || (effectiveClosedReason(hc) === 'settled_pending' && closedPaymentState(hc) === 'settled')" tone="success">已結算</StatusBadge>
                          <StatusBadge v-else tone="neutral">已完課</StatusBadge>
                        </div>
                        <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-x-4 tw:gap-y-2 tw:md:grid-cols-4">
                          <div class="tw:min-w-0">
                            <dt :class="factRow.label">老師</dt>
                            <dd :class="[factRow.value, 'tw:m-0 tw:wrap-anywhere']">{{ hc.teacher_name || '—' }}</dd>
                          </div>
                          <div class="tw:min-w-0">
                            <dt :class="factRow.label">費用</dt>
                            <dd :class="[factRow.value, dataTable.amount, 'tw:m-0 tw:wrap-anywhere']">{{ unitPriceDisplay(hc) }}</dd>
                          </div>
                          <div v-if="hc.payment_type === 'session'">
                            <dt :class="factRow.label">堂數</dt>
                            <dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums']">{{ hc.used_sessions || 0 }} / {{ hc.sessions_purchased || 0 }}</dd>
                          </div>
                          <div v-if="hc.last_paid_at" class="tw:min-w-0">
                            <dt :class="factRow.label">繳費</dt>
                            <dd :class="[factRow.value, 'tw:m-0 tw:tabular-nums tw:wrap-anywhere']">{{ hc.last_paid_at }}</dd>
                          </div>
                        </dl>
                        <section class="student-course-dates student-course-dates--history tw:mt-3 tw:border-0 tw:border-t tw:border-solid tw:border-border tw:pt-3" :aria-labelledby="`student-history-dates-${student.id}-${hc.id}`">
                          <div class="student-course-dates__header tw:flex tw:items-center tw:justify-between tw:gap-3">
                            <div>
                              <span :class="factRow.label">完整上課日期</span>
                              <strong :class="[factRow.value, 'tw:tabular-nums']" :id="`student-history-dates-${student.id}-${hc.id}`">{{ studentCourseDateSummary(hc) }}</strong>
                            </div>
                            <button
                              v-if="studentCourseSessionPreview(student.id, hc).overflow > 0"
                              type="button"
                              :class="['student-course-dates__toggle', rowAction.secondary, 'tw:gap-1']"
                              :aria-expanded="isStudentCourseDatesExpanded(student.id, hc)"
                              @click.stop="toggleStudentCourseDates(student.id, hc)"
                            >
                              <span class="material-symbols-outlined tw:text-[1.25em]" aria-hidden="true">{{ isStudentCourseDatesExpanded(student.id, hc) ? 'expand_less' : 'expand_more' }}</span>
                              {{ isStudentCourseDatesExpanded(student.id, hc) ? '收合日期' : `再顯示 ${studentCourseSessionPreview(student.id, hc).overflow} 堂` }}
                            </button>
                          </div>
                          <div v-if="isStudentCourseSessionsLoading(student.id)" :class="['student-course-dates__state', DATES_STATE, DATES_QUIET]" role="status">上課日期載入中…</div>
                          <div v-else-if="studentCourseSessionsLoadError(student.id)" :class="['student-course-dates__state student-course-dates__state--error', DATES_STATE, toneText.danger]" role="alert">
                            <span>上課日期暫時無法載入。</span>
                            <button type="button" :class="rowAction.secondary" @click.stop="retryLoadStudentCourseSessions(student.id)">重試</button>
                          </div>
                          <ol v-else-if="studentCourseSessionPreview(student.id, hc).total > 0" class="student-course-dates__list tw:m-0 tw:mt-2.5 tw:grid tw:list-none tw:gap-1.5 tw:p-0">
                            <StudentCourseSessionRow
                              v-for="session in studentCourseSessionPreview(student.id, hc).visible"
                              :key="studentCourseSessionRowKey(session, hc.id)"
                              :session="session"
                              :course-label="getStudentCourseSubjectDisplayLabel(hc)"
                              :can-open="canOpenCourseSessions"
                              @open="openStudentCourseSession(hc, $event)"
                            />
                          </ol>
                          <div v-else :class="['student-course-dates__state', DATES_STATE, DATES_QUIET]">目前沒有可顯示的上課日期。</div>
                        </section>
                        <div class="sl-history-card__actions tw:mt-3 tw:flex tw:flex-wrap tw:gap-2">
                          <button type="button" :class="rowAction.secondary" @click="editCourse(hc)">編輯</button>
                          <button v-if="courseHistoryReason(hc) === 'completed'" type="button" :class="rowAction.secondaryWrap" @click="openAddSessionsForCourse(hc)">{{ isTutoringCourse(hc) ? '延續輔導課（不收費）' : isTrialCourse(hc) ? '轉為正式課程' : RENEW_LESSONS_LABEL }}</button>
                          <button v-if="effectiveClosedReason(hc) !== 'waived'" type="button" :class="rowAction.dangerWrap" @click="deleteCourse(hc)">刪除</button>
                        </div>
                      </article>
                    </div>
                  </div>
                </CollapsibleGroup>
                </template>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      </div>
      <div v-else-if="!hasStudentBranch" class="tw:flex tw:flex-col tw:items-center tw:gap-3 tw:px-5 tw:py-8 tw:text-center">
        <Building2 :size="24" class="tw:text-tpl-secondary" aria-hidden="true" />
        <h3 class="tw:text-tpl-body tw:font-semibold">請先選擇分校</h3>
        <p :class="dataTable.sub">選擇分校後，這裡會顯示該分校的學生資料。</p>
      </div>
      <div v-else-if="hasStudentFilters" class="tw:flex tw:flex-col tw:items-center tw:gap-3 tw:px-5 tw:py-8 tw:text-center">
        <SearchX :size="24" class="tw:text-tpl-secondary" aria-hidden="true" />
        <h3 class="tw:text-tpl-body tw:font-semibold">找不到符合條件的學生</h3>
        <p :class="dataTable.sub">請調整搜尋或篩選條件，或清除篩選查看全部在學學生。</p>
        <Button type="button" variant="ghost" :class="[control.row, 'tw:text-foreground tw:transition-colors tw:motion-reduce:transition-none']" @click="clearStudentFilters">清除篩選</Button>
      </div>
      <div v-else class="tw:flex tw:flex-col tw:items-center tw:gap-3 tw:px-5 tw:py-8 tw:text-center">
        <GraduationCap :size="24" class="tw:text-tpl-secondary" aria-hidden="true" />
        <h3 class="tw:text-tpl-body tw:font-semibold">{{ showHistoricalCourses ? '目前無學生資料' : '目前沒有進行中的學生/課程' }}</h3>
        <p :class="dataTable.sub">{{ showHistoricalCourses ? '請點擊「新增學生」或匯入 CSV。' : '可切換「顯示已結業/歷史課程」查看歷史資料。' }}</p>
        <Button type="button" variant="outline" :class="[control.row, 'tw:text-foreground tw:transition-colors tw:motion-reduce:transition-none']" @click="openAddStudent"><Plus :size="20" aria-hidden="true" />新增學生</Button>
      </div>
      </div>
    </div>

    <!-- Add/Edit Student Modal -->
    <Dialog :open="studentEditorOpen" @update:open="open => { if (!open) dismissStudentModal(); }">
      <!-- Unmount the form at logical close to keep the controls and edit state in sync. -->
      <DialogContent
        v-if="studentEditorOpen"
        data-private-clicks
        aria-modal="true"
        class="tw:flex tw:max-h-[calc(100dvh-2rem)] tw:flex-col tw:gap-0 tw:p-0"
        :show-close-button="false"
      >
        <header class="tw:shrink-0 tw:border-b tw:border-border tw:px-4 tw:py-4 tw:sm:px-6">
          <DialogTitle class="tw:text-tpl-list"><span id="student-modal-title">{{ editingStudentId ? '編輯學生' : '新增學生' }}</span></DialogTitle>
          <DialogDescription class="tw:sr-only">維護學生的基本資料與聯絡資訊。</DialogDescription>
        </header>

        <div class="tw:min-h-0 tw:overflow-y-auto tw:overscroll-contain tw:px-4 tw:py-4 tw:sm:px-6">
          <fieldset :disabled="studentSaving" class="tw:m-0 tw:min-w-0 tw:space-y-5 tw:border-0 tw:p-0">
            <section class="tw:grid tw:gap-3">
              <h3 class="tw:m-0 tw:text-tpl-body tw:font-semibold">基本資料</h3>
              <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <div class="tw:grid tw:gap-1.5">
                  <Label for="student-name">姓名 <span :class="toneText.danger" aria-hidden="true">*</span></Label>
                  <Input id="student-name" v-model="studentForm.name" aria-required="true" :class="STUDENT_EDITOR_INPUT" placeholder="請輸入學生姓名" />
                </div>
                <div class="tw:grid tw:gap-1.5">
                  <Label for="student-grade">年級</Label>
                  <select id="student-grade" v-model="studentForm.grade" :class="STUDENT_EDITOR_SELECT">
                    <option v-for="g in GRADES" :key="g.value" :value="g.value">{{ g.label }}</option>
                  </select>
                </div>
                <div class="tw:grid tw:gap-1.5 tw:sm:col-span-2">
                  <Label for="student-school">就讀學校</Label>
                  <SchoolNameInput
                    input-id="student-school"
                    v-model="studentForm.school"
                    :auth-token="schoolAuthToken"
                    :campus-id="props.branchId"
                    placeholder="例：大安國中"
                  />
                </div>
              </div>
            </section>

            <p v-if="!multiGuardianEnabled && guardianError" :class="['tw:m-0', toneText.danger]" role="alert">{{ guardianError }}</p>
            <section v-if="showLegacyParentFields" class="tw:grid tw:gap-3">
              <h3 class="tw:m-0 tw:text-tpl-body tw:font-semibold">家長資訊</h3>
              <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <div class="tw:grid tw:gap-1.5">
                  <Label for="student-parent-name">家長姓名</Label>
                  <Input id="student-parent-name" v-model="studentForm.parent_name" :class="STUDENT_EDITOR_INPUT" placeholder="請輸入家長姓名" />
                </div>
                <div class="tw:grid tw:gap-1.5">
                  <Label for="student-parent-phone">家長手機</Label>
                  <Input id="student-parent-phone" v-model="studentForm.parent_phone" :class="STUDENT_EDITOR_INPUT" placeholder="09xxxxxxxx" />
                </div>
              </div>
            </section>

            <section class="tw:grid tw:gap-3">
              <h3 class="tw:m-0 tw:text-tpl-body tw:font-semibold">RFID 卡片</h3>
              <div class="tw:grid tw:gap-1.5">
                <Label v-if="!studentForm.cardUnknown" for="student-rfid">{{ studentForm.pendingCard ? '待儲存的卡片' : 'RFID' }}</Label>
                <p v-if="studentForm.cardUnknown" :class="['tw:m-0', dataTable.sub]" role="status">請重新開啟學生資料核對卡片。</p>
                <Input v-else id="student-rfid" :model-value="studentForm.pendingCard || studentForm.rfid" readonly :class="[STUDENT_EDITOR_INPUT, 'tw:bg-muted']" placeholder="刷卡後點「綁定卡片」" />
                <div v-if="!studentForm.cardUnknown" class="tw:flex tw:flex-wrap tw:gap-2">
                  <button type="button" :class="rowAction.secondary" :disabled="studentSaving || studentForm.cardBusy" @click="bindRfidFromTemp">{{ studentForm.rfid ? '重新綁定卡片' : '綁定卡片' }}</button>
                  <button v-if="studentForm.pendingCard" type="button" :class="rowAction.secondary" :disabled="studentSaving || studentForm.cardBusy" @click="studentForm.pendingCard = ''">取消這次讀卡</button>
                  <button v-else-if="editingStudentId && studentForm.rfid" type="button" :class="rowAction.secondary" :disabled="studentSaving || studentForm.cardBusy" @click="unbindStudentRfid">解除綁定</button>
                </div>
              </div>
            </section>

            <section v-if="editingStudentId" class="tw:grid tw:justify-items-start tw:gap-3">
              <h3 class="tw:m-0 tw:text-tpl-body tw:font-semibold">LINE 綁定家長</h3>
              <p v-if="lineBindingsLoading" :class="['tw:m-0', dataTable.sub]" role="status">載入中…</p>
              <p v-else-if="lineBindings.length === 0" :class="['tw:m-0', dataTable.sub]">尚未有家長透過 LINE 綁定此學生</p>
              <ul v-else class="tw:m-0 tw:grid tw:w-full tw:list-none tw:divide-y tw:divide-border tw:p-0">
                <li v-for="b in lineBindings" :key="b.id" class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-2 tw:py-2">
                  <span class="tw:text-tpl-body tw:font-medium tw:wrap-anywhere">{{ lineBindingDisplay(b).label }}</span>
                  <span :class="dataTable.sub">{{ lineBindingDisplay(b).date }}</span>
                </li>
              </ul>
              <button v-if="canIssuePairingCode" type="button" :class="rowAction.secondary" data-testid="line-pairing-open" @click="openPairing(students.find((s) => s.id === editingStudentId))">產生綁定 QR</button>
              <button type="button" :class="rowAction.secondary" @click="goToBindingManagement(students.find((s) => s.id === editingStudentId))">前往家長 LINE 綁定</button>
            </section>

            <section v-if="editingStudentId && multiGuardianEnabled" class="tw:grid tw:gap-3">
              <h3 class="tw:m-0 tw:text-tpl-body tw:font-semibold">家長／監護人</h3>
              <p :class="['tw:m-0', dataTable.sub]">主要聯絡人的姓名與手機即為本學生家長資訊來源；請在此維護，勿再另填一組家長欄位。</p>
              <p v-if="guardiansLoading" :class="['tw:m-0', dataTable.sub]" role="status">載入中…</p>
              <p v-else-if="!hasContactGuardian" :class="['tw:m-0', dataTable.sub]">
                尚無監護人紀錄
                <span v-if="studentForm.parent_name || studentForm.parent_phone">
                  （既有家長：{{ studentForm.parent_name || '—' }}／{{ studentForm.parent_phone || '—' }}，請新增為監護人）
                </span>
              </p>
              <ul v-if="guardians.length" class="tw:m-0 tw:grid tw:list-none tw:divide-y tw:divide-border tw:p-0">
                <li v-for="g in guardians" :key="g.id" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:py-2">
                  <span class="tw:text-tpl-body tw:font-medium tw:wrap-anywhere">{{ g.display_name || (g.source === 'pairing_qr' ? 'LINE 掃碼綁定' : '未命名') }} · {{ guardianRoleLabel(g.role) }}{{ g.is_primary ? ' · 主要聯絡人' : '' }}</span>
                  <span :class="[dataTable.sub, 'tw:grow tw:wrap-anywhere']">{{ g.phone || g.line_user_id_masked || '—' }}</span>
                  <button type="button" :class="rowAction.dangerWrap" @click="removeGuardian(g.id)">解除</button>
                </li>
              </ul>
              <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <div class="tw:grid tw:gap-1.5">
                  <Label for="student-guardian-name">監護人姓名</Label>
                  <Input id="student-guardian-name" v-model="guardianForm.display_name" :class="STUDENT_EDITOR_INPUT" placeholder="姓名" />
                </div>
                <div class="tw:grid tw:gap-1.5">
                  <Label for="student-guardian-phone">監護人手機</Label>
                  <Input id="student-guardian-phone" v-model="guardianForm.phone" :class="STUDENT_EDITOR_INPUT" placeholder="手機" />
                </div>
                <div class="tw:grid tw:gap-1.5">
                  <Label for="student-guardian-role">關係</Label>
                  <select id="student-guardian-role" v-model="guardianForm.role" :class="STUDENT_EDITOR_SELECT">
                    <option value="father">爸爸</option>
                    <option value="mother">媽媽</option>
                    <option value="guardian">監護人</option>
                    <option value="other">其他</option>
                  </select>
                </div>
                <label for="student-guardian-primary" class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2 tw:self-end tw:text-tpl-body">
                  <input id="student-guardian-primary" type="checkbox" v-model="guardianForm.is_primary" class="tw:size-4 tw:accent-primary" /> 設為主要聯絡人
                </label>
              </div>
              <div>
                <button type="button" :class="rowAction.secondary" @click="addGuardian">新增</button>
              </div>
              <p v-if="guardianError" :class="['tw:m-0 tw:text-tpl-caption', toneText.danger]" role="alert">{{ guardianError }}</p>
            </section>

            <section v-if="editingStudentId && siblings" class="tw:grid tw:gap-3" data-testid="student-siblings">
              <h3 class="tw:m-0 tw:text-tpl-body tw:font-semibold">手足（同一位家長）</h3>
              <ul v-if="siblings.length" class="tw:m-0 tw:grid tw:list-none tw:divide-y tw:divide-border tw:p-0">
                <li v-for="s in siblings" :key="s.id" class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-2 tw:py-2">
                  <span class="tw:text-tpl-body tw:font-medium tw:wrap-anywhere">{{ s.name }}</span>
                  <span :class="dataTable.sub">{{ [getGradeLabel(s.grade), s.status === 'active' ? '' : '目前沒有在學'].filter(Boolean).join('・') }}</span>
                </li>
              </ul>
              <p v-else :class="['tw:m-0', dataTable.sub]">沒有找到。兩位學生的家長手機填同一支，就會自動出現在這裡。</p>
            </section>

            <section class="tw:grid tw:gap-3">
              <h3 class="tw:m-0 tw:text-tpl-body tw:font-semibold">其他</h3>
              <div v-if="editingStudentId" class="tw:grid tw:gap-1.5">
                <Label for="student-edit-status">學生狀態</Label>
                <select id="student-edit-status" v-model="studentForm.status" :class="STUDENT_EDITOR_SELECT">
                  <option value="active">在學中</option>
                  <option value="graduated">已畢業</option>
                  <option value="paused">暫停中</option>
                  <option value="transferred">已轉校</option>
                </select>
              </div>
              <div class="tw:grid tw:gap-1.5">
                <Label for="student-notes">備註</Label>
                <Textarea id="student-notes" v-model="studentForm.notes" rows="2" class="tw:text-tpl-body!" placeholder="特殊需求、過敏、家長偏好等…" />
                <div v-if="studentForm.latest_payment_note" class="tw:grid tw:gap-1 tw:rounded-md tw:bg-muted tw:p-3 tw:text-tpl-caption" role="note">
                  <strong>最近已確認入帳備註（自動）</strong>
                  <p class="tw:m-0 tw:whitespace-pre-wrap tw:wrap-anywhere">{{ studentForm.latest_payment_note }}</p>
                  <small :class="dataTable.sub">由帳務回報自動帶入，不會覆蓋上方的學生長期備註。</small>
                </div>
              </div>
            </section>
          </fieldset>
        </div>

        <p v-if="studentSaveError" :class="['tw:m-0 tw:max-h-32 tw:shrink-0 tw:overflow-y-auto tw:px-4 tw:py-2 tw:text-tpl-body', toneText.danger]" role="alert">{{ studentSaveError }}</p>
        <DialogFooter class="tw:shrink-0 tw:flex-row tw:justify-end tw:border-t tw:border-border tw:px-4 tw:py-3 tw:sm:px-6">
          <Button type="button" variant="outline" :class="control.row" :disabled="studentSaving" @click="dismissStudentModal">取消</Button>
          <Button type="button" :class="control.row" :disabled="studentSaving || studentForm.cardBusy" @click="submitStudent">{{ studentSaving ? '儲存中…' : '儲存' }}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- Edit Course Modal -->
    <Dialog :open="courseEditorOpen" @update:open="open => { if (!open) closeCourseModal(); }">
      <DialogContent
        v-if="courseEditorOpen"
        data-private-clicks
        aria-modal="true"
        :class="STUDENT_TOOL_DIALOG"
        :show-close-button="false"
        @escape-key-down="guardCourseDismissal"
        @interact-outside="guardCourseDismissal"
      >
        <header :class="STUDENT_TOOL_HEADER">
          <DialogTitle class="tw:text-tpl-list"><span id="course-modal-title">編輯課程</span></DialogTitle>
          <DialogDescription class="tw:sr-only">編輯目前選取的課程設定。</DialogDescription>
        </header>
        <!-- The scroll container is a plain div: a <fieldset> ignores min-height:0 as a flex item, so the form pushed the footer over itself. -->
        <div :class="STUDENT_TOOL_BODY" data-testid="course-edit-body">
        <fieldset class="tw:m-0 tw:min-w-0 tw:space-y-4 tw:border-0 tw:p-0" :disabled="courseEditSaving">
          <CourseEditForm
            ref="editFormRef"
            v-model="courseForm"
            :teachers="editTeacherOptions"
            :rooms="editRoomOptions"
            :teaching-campus-options="editTeachingCampusOptions"
            :teaching-campus-loading="partnerEditLoading"
            :subjects="subjectOptions"
            :day-options="dayOptions"
            :time-options="TIME_OPTIONS_30"
            :settlement-day-options="settlementDayOptions"
            :student-grade="selectedStudent?.grade || selectedStudent?.ClassID || null"
            :branch-id="props.branchId"
            :package-info="editPackageInfo"
            :context-title="editContextTitle"
            :slot-conflicts="courseEditConflicts"
            @open-billing="handleOpenBillingFromEdit"
          />

          <div v-if="courseForm.payment_type === 'session'" class="tw:flex tw:justify-end">
            <button type="button" :class="rowAction.secondaryWrap" @click="goToCourseMgmtOps({ id: editingCourseId, student_id: courseForm.student_id }, selectedStudent?.name)">補課／補登請至課程管理 →</button>
          </div>
        </fieldset>
        </div>
        <CourseEditStatus :course="editingCourseRaw" :dirty="courseFormDirty" :error="courseEditError" :error-action="courseEditNeedsAdjustment ? '到這門課調整堂數' : ''" :blocked-reason="courseEditBlockedReason" @error-action="openLessonAdjustment" />
        <DialogFooter :class="STUDENT_TOOL_FOOTER">
          <Button type="button" variant="outline" :class="control.row" :disabled="courseEditSaving" @click="closeCourseModal">取消</Button>
          <Button type="button" :class="control.row" :disabled="courseEditSaving || editFormRef?.hasErrors" @click="submitCourse">
            <Loader2 v-if="courseEditSaving" class="tw:animate-spin tw:motion-reduce:animate-none" aria-hidden="true" />
            {{ courseEditSaving ? '儲存中…' : '儲存' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ToastWithUndo ref="toastRef" />

    <!-- PRD v2 D2: the student's billing opens here, on the page the director is already on. -->
    <AccountingLedgerModal
      :show="ledgerOpen"
      :student-class-id="ledgerStudentClassId"
      :branch-id="props.branchId"
      @close="ledgerOpen = false"
      @changed="loadStudents"
    />

    <UniversalClassScheduler
      v-if="showCourseModal && !editingCourseId"
      title="新增課程"
      submit-label="建立課程"
      :branch-id="props.branchId"
      :branch-name="currentBranchName"
      :partner-campuses="partnerCampuses"
      :students="schedulerStudents"
      :teachers="teachers"
      :rooms="rooms"
      :initial-student-id="selectedStudentSchedulerId"
      :allow-package-mode="true"
      :reload-courses="loadAllStudentCourses"
      mode="create"
      @cancel="closeCourseModal"
      @success="handleUniversalSchedulerSuccess"
      @duplicate-course="handleSchedulerDuplicate"
    />

    <MonthlyBatchRenewModal
      :show="!!batchRenewStudent || campusRenewOpen"
      :student-name="batchRenewStudent?.name || ''"
      :courses="batchRenewStudent ? getRenewableMonthlyCourses(batchRenewStudent.id) : (campusRenewOpen ? campusRenewCourses : [])"
      @close="batchRenewStudent = null; campusRenewOpen = false"
      @done="loadAllStudentCourses"
    />

    <RenewMonthlyModal
      :show="showRenewMonthlyModal"
      :form="renewMonthlyForm"
      :submitting="renewMonthlySubmitting"
      :warnings="renewMonthlyWarnings"
      @close="closeRenewMonthlyModal"
      @preview-change="loadRenewMonthlyPreview"
      @submit="submitRenewMonthly"
    />

    <Dialog :open="studentsPageActive && Boolean(renewals.loading || renewals.problem || renewals.summary)"
      @update:open="open => { if (!open) closeRenewalNotice(); }">
      <DialogContent :show-close-button="false" data-private-clicks>
        <DialogTitle>{{ renewals.scope?.progress || '逐門續課' }}</DialogTitle>
        <DialogDescription role="status">{{ renewals.summary || renewals.problem || '正在核對學生與課程…' }}</DialogDescription>
        <DialogFooter :class="STUDENT_TOOL_FOOTER">
          <Button type="button" variant="outline" :class="control.row" @click="closeRenewalNotice">{{ renewals.summary ? '完成' : '結束' }}</Button>
          <Button v-if="renewals.problem" type="button" variant="outline" :class="control.row" @click="renewals.advance()">略過</Button>
          <Button v-if="renewals.problem" type="button" :class="control.row" @click="renewals.retry">重新查詢</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <!-- Add Sessions Modal -->
    <Dialog :open="showSessionsModal && studentsPageActive" @update:open="open => { if (!open) closeSessionForm(); }">
      <DialogContent data-private-clicks aria-modal="true" :class="STUDENT_TOOL_DIALOG" :show-close-button="false">
        <header :class="STUDENT_TOOL_HEADER">
          <p v-if="renewals.scope" class="tw:mb-1 tw:text-tpl-body tw:break-words tw:text-tpl-secondary" role="status">
            {{ renewals.scope.progress }} · {{ selectedStudent?.name }} · 已建立 {{ renewals.reviewed }} 門
          </p>
          <DialogTitle class="tw:text-tpl-list"><span id="sessions-modal-title">{{ isTutoringCourse(selectedCourse) ? '延續輔導課（不收費）' : RENEW_LESSONS_LABEL }} — {{ getStudentCourseSubjectDisplayLabel(selectedCourse) }}</span></DialogTitle>
          <DialogDescription class="tw:sr-only">確認學生、原課程安排、剩餘堂數與新批次資料。</DialogDescription>
        </header>
        <div :key="renewals.scope?.courseId" :class="STUDENT_TOOL_BODY">
          <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:gap-3">
            <div class="tw:min-w-0">
              <dt :class="factRow.label">學生</dt>
              <dd :class="[factRow.value, 'tw:m-0 tw:wrap-anywhere']">{{ selectedStudent?.name }}</dd>
            </div>
            <div v-if="!isPackageMember(selectedCourse)" class="tw:min-w-0">
              <dt :class="factRow.label">目前剩餘（此課程）</dt>
              <dd :class="[isLowRemaining(modalRemainingSessions(selectedCourse)) ? toneText.warning : 'tw:text-foreground', 'tw:m-0 tw:text-tpl-list tw:font-bold tw:tabular-nums']">
                {{ modalRemainingSessions(selectedCourse) }} 堂
              </dd>
              <dd v-if="isLowRemaining(modalRemainingSessions(selectedCourse))" :class="[toneText.warning, 'tw:m-0 tw:mt-1 tw:text-tpl-caption']">
                {{ isTutoringCourse(selectedCourse) ? '（即將用完，可建立下一期）' : '（即將用完，建議盡快續課）' }}
              </dd>
            </div>
            <div class="tw:min-w-0">
              <dt :class="factRow.label">原課程老師</dt>
              <dd :class="[factRow.value, 'tw:m-0 tw:wrap-anywhere']">{{ selectedCourse?.teacher_name || '待指派' }}</dd>
            </div>
            <div class="tw:col-span-2 tw:min-w-0">
              <dt :class="factRow.label">原課程上課時段</dt>
              <dd :class="[factRow.value, 'tw:m-0 tw:wrap-anywhere tw:tabular-nums']">{{ renewalScheduleLabel }}</dd>
            </div>
          </dl>
          <p v-if="!isPackageMember(selectedCourse)" :class="[toneText.warning, 'tw:m-0 tw:text-tpl-caption']">
            {{ isTutoringCourse(selectedCourse)
              ? '複製原課程設定建立下一期，保留前後期關聯。固定排課沿用原星期時段，手動排課仍需逐堂安排。費用 0 元、不建立帳單或付款義務；原課程及歷史紀錄不變。'
              : '加買堂數：原本還沒上完的課照常上，不會被結案。新買的堂數會建立一筆新的未繳課程批次，接在最後一堂之後排課。原課程要等已繳費、堂數全部用完，才會自動結清。'
            }}
          </p>
          <div v-if="!(isTutoringCourse(selectedCourse) && selectedCourse?.payment_type === 'monthly')" class="tw:grid tw:gap-1.5">
            <Label for="student-renew-count">{{ isTutoringCourse(selectedCourse) ? '下一期堂數' : `${RENEW_LESSONS_LABEL}堂數` }}</Label>
            <Input :disabled="addSessionsSubmitting || renewals.uncertain" id="student-renew-count" v-model.number="addSessionCount" type="number" inputmode="numeric" min="1" step="1" aria-label="續課堂數" placeholder="8" :class="STUDENT_EDITOR_INPUT" />
          </div>
          <div v-if="!isPackageMember(selectedCourse)" class="tw:grid tw:gap-1.5">
            <Label for="student-renew-start">{{ isTutoringCourse(selectedCourse) ? '下一期開始日期（須在原課程最後堂次之後）' : '新批次開始日期' }}</Label>
            <Input :disabled="addSessionsSubmitting || renewals.uncertain" id="student-renew-start" v-model="addSessionStartDate" type="date" :class="STUDENT_EDITOR_INPUT" />
          </div>
          <div v-if="!isPackageMember(selectedCourse) && addSessionPrice != null" class="tw:grid tw:gap-1.5">
            <Label for="student-renewal-session-price">新批次單堂費用</Label>
            <Input :disabled="addSessionsSubmitting || renewals.uncertain" id="student-renewal-session-price" v-model.number="addSessionPrice" type="number" min="0" step="any" :class="STUDENT_EDITOR_INPUT" />
          </div>
          <RenewalTimeFields v-if="!isPackageMember(selectedCourse) && !isTutoringCourse(selectedCourse)"
            :form="newBatch" :disabled="addSessionsSubmitting || renewals.uncertain" />
          <div v-if="isTutoringCourse(selectedCourse) && selectedCourse?.payment_type === 'monthly'" class="tw:grid tw:gap-1.5">
            <Label for="student-renew-end">下一期結束日期</Label>
            <Input :disabled="addSessionsSubmitting || renewals.uncertain" id="student-renew-end" v-model="tutoringEndDate" type="date" :min="addSessionStartDate" :class="STUDENT_EDITOR_INPUT" />
          </div>
          <PackageRenewalHistory v-if="isPackageMember(selectedCourse)" :state="packageHistory" :value="addSessionCount"
            :disabled="addSessionsSubmitting" @reload="addSessionsError = ''; addSessionCount = ''; reloadHistory()" />
          <p v-else-if="addSessionCount > 0" :class="['tw:m-0', dataTable.sub]">
            <template v-if="isTutoringCourse(selectedCourse)">下一期費用：<strong>0 元，無須繳費</strong></template>
            <template v-else>
              將新增一筆 <strong>{{ addSessionCount }}</strong> 堂的未繳課程批次（不再併入原課程）
            </template>
          </p>
          <p v-if="addSessionsError" :class="[toneText.danger, 'tw:m-0 tw:rounded-md tw:bg-[var(--ds-danger-wash)] tw:p-3 tw:text-tpl-caption']" role="alert" aria-live="assertive">
            {{ addSessionsError }}
          </p>
        </div>
        <DialogFooter :class="STUDENT_TOOL_FOOTER">
          <Button type="button" variant="outline" :class="control.row" :disabled="addSessionsSubmitting || renewals.checking" @click="closeSessionForm">{{ renewals.scope ? '結束' : '取消' }}</Button>
          <Button v-if="renewals.scope" type="button" variant="outline" :class="control.row"
            :disabled="addSessionsSubmitting || renewals.checking" @click="renewals.advance()">{{ renewals.uncertain ? '保留待查' : '略過' }}</Button>
          <Button v-if="renewals.uncertain" type="button" :class="control.row" :disabled="renewals.checking" @click="checkRenewalResult">查詢結果</Button>
          <Button v-else type="button" :class="control.row" :disabled="addSessionsSubmitting || (isPackageMember(selectedCourse) && !packageHistory.data?.editable)" @click="submitAddSessions">
            {{ addSessionsSubmitting ? '處理中…' : renewals.scope ? '預覽續課' : isTutoringCourse(selectedCourse) ? '確認建立下一期輔導課' : '確認續課' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <EnrollmentConflictDecisionModal
      :show="showDuplicateInterceptModal"
      :attempted-payment-type="String(interceptOriginalPayload?.payment_type || '')"
      :conflicts="duplicateConflicts"
      :student-name="interceptPendingStudent?.name || ''"
      :class-type="interceptPendingClassType"
      :submitting="forceSubmitting"
      :subject-label-fn="getSubjectLabel"
      @cancel="showDuplicateInterceptModal = false"
      @purchase="interceptGoToPurchase"
      @manual-session="(c) => { showDuplicateInterceptModal = false; openManualSessionInCourseMgmt(interceptPendingStudent?._laravelId ?? interceptPendingStudent?.id, c.existing_course_id); }"
      @decision="onEnrollmentConflictDecision"
    />
    <Dialog :open="showSchoolMerge && studentsPageActive" @update:open="showSchoolMerge = $event">
      <DialogContent class="tw:max-h-[calc(100dvh-2rem)] tw:max-w-2xl tw:overflow-y-auto tw:overscroll-contain tw:p-4 tw:sm:p-6">
        <DialogTitle class="tw:text-tpl-list">學校整理</DialogTitle>
        <DialogDescription class="tw:sr-only">把不同寫法的同一所學校合併成一個名稱</DialogDescription>
        <SchoolMergePanel v-if="showSchoolMerge" :branch-id="props.branchId" @changed="loadStudents({ quiet: true })" />
      </DialogContent>
    </Dialog>

    <!-- Grade Promotion Modal — server preview/confirm (#297 Phase A); no course Stop. -->
    <Dialog :open="showGradePromotion && studentsPageActive" @update:open="open => { if (!open && !gradePromotionConfirming) closeGradePromotion(); }">
      <DialogContent data-private-clicks aria-modal="true" :class="[STUDENT_TOOL_DIALOG, 'tw:sm:max-w-xl']" :show-close-button="false">
        <header :class="STUDENT_TOOL_HEADER">
          <DialogTitle class="tw:text-tpl-list"><span id="grade-promotion-modal-title">年級升級</span></DialogTitle>
        </header>
        <div :class="STUDENT_TOOL_BODY">
          <DialogDescription class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">
            行政預設日 {{ gradePromotionAdminDate || '8/1' }}；確認後寫入伺服器批次紀錄。
            H3 僅標記畢業（不自動停課）。已於此學年升級者不可再執行。
          </DialogDescription>
          <div v-if="!gradePromotionLoading && gradePromotionGradeOptions.length > 1" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2" role="group" aria-label="只升級這些年級">
            <span :class="dataTable.sub">只升級這些年級（不選＝全部）：</span>
            <FilterChip
              v-for="g in gradePromotionGradeOptions"
              :key="g"
              :active="gradePromotionGrades.includes(g)"
              @click="toggleGradePromotionGrade(g)"
            >{{ getGradeLabel(g) || g }}</FilterChip>
          </div>
          <p v-if="gradePromotionLoading" :class="['tw:m-0', dataTable.sub]" role="status">載入預覽中…</p>
          <p v-else-if="gradePromotionError" :class="['tw:m-0 tw:text-tpl-caption', toneText.danger]" role="alert">{{ gradePromotionError }}</p>
          <div v-else-if="promotionPreview.length > 0" class="tw:overflow-x-auto tw:rounded-md tw:border tw:border-border">
            <table :class="[dataTable.table, 'tw:w-full']">
              <thead>
                <tr>
                  <th scope="col" :class="dataTable.head">選取</th>
                  <th scope="col" :class="dataTable.head">學生與狀態</th>
                  <th scope="col" :class="dataTable.head">年級變更</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="p in promotionPreview" :key="p.student_id">
                  <td :class="dataTable.cell">
                    <Checkbox
                      v-if="p.actionable"
                      :model-value="!gradePromotionEffectiveExcluded.has(p.student_id)"
                      :disabled="lockedByCohort(p, gradePromotionGrades)"
                      :aria-label="`選取 ${p.name}`"
                      :class="checkBox"
                      @update:model-value="onGradePromotionExcludeChange(p.student_id, $event)"
                    />
                  </td>
                  <th scope="row" :class="[dataTable.cell, 'tw:align-top tw:normal-case']">
                    <span class="tw:font-semibold">{{ p.name }}</span>
                    <span :class="dataTable.sub">
                      <template v-if="p.already_promoted">本季已升級</template>
                      <template v-else-if="!p.actionable">略過</template>
                      <template v-else>待確認</template>
                    </span>
                  </th>
                  <td :class="[dataTable.cell, 'tw:align-top']">
                    <div :class="dataTable.sub">目前 {{ getGradeLabel(p.from_grade) || '—' }}</div>
                    <div class="tw:mt-1">
                      <span :class="dataTable.sub">升級後</span>
                      <strong :class="p.graduated ? toneText.danger : undefined">
                        {{ p.graduated ? '畢業' : (getGradeLabel(p.to_grade) || '—') }}
                      </strong>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-else :class="['tw:m-0', dataTable.sub]">沒有可預覽的在學學生</p>
        </div>
        <DialogFooter :class="STUDENT_TOOL_FOOTER">
          <Button type="button" variant="outline" :class="control.row" :disabled="gradePromotionConfirming" @click="closeGradePromotion">取消</Button>
          <Button type="button" :class="control.row" @click="executeGradePromotion" :disabled="gradePromotionConfirming || gradePromotionActionableSelectedCount === 0">
            確認升級（{{ gradePromotionActionableSelectedCount }}）
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <StudentLearningTimeline
      :show="studentsPageActive && !!timelineStudent"
      :student-id="timelineStudent?.id"
      :student-name="timelineStudent?.name || ''"
      :branch-id="branchId"
      :student-grade="timelineStudent?.grade || ''"
      :user-role="userRole"
      @close="timelineStudent = null"
    />

    <IdentityLinkModal
      :show="showIdentityModal"
      v-model:query="identityQuery"
      :students="identityStudents"
      :groups="identityGroups"
      :selected-ids="selectedIdentityStudentIds"
      :audit="identityAudit"
      :loading="identityLoading"
      :saving="identitySaving"
      :error="identityError"
      @close="closeIdentityModal"
      @search="searchIdentityStudents"
      @toggle="toggleIdentityCandidate"
      @link="linkIdentityStudents"
      @update-mode="updateIdentityMode"
      @load-audit="loadIdentityAudit"
    />
  </div>
  <div v-if="toastVisible && studentsPageActive" class="toast-notification tw:fixed tw:bottom-24 tw:left-1/2 tw:z-[var(--ds-z-toast)] tw:max-w-[calc(100vw-2rem)] tw:-translate-x-1/2 tw:rounded-full tw:bg-foreground tw:px-6 tw:py-2.5 tw:text-center tw:text-tpl-caption tw:text-background tw:shadow-tpl-card tw:md:bottom-8" role="status">{{ toastMsg }}</div>
  <ConfirmDialogHost />
  <LinePairingDialog :student="pairingStudent" @close="closePairing" />
</template>

<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import ConfirmDialogHost from '../components/course-management/ConfirmDialogHost.vue';
import { isDirectorRole } from '../lib/roleCapabilities.js';
import LineBindingEntry from '../components/LineBindingEntry.vue';
import LinePairingDialog from '../components/LinePairingDialog.vue';
import { useRenewalSelection } from '../composables/useRenewalSelection.js';
import { useScopedConfirm } from '../composables/useConfirmDialog';
import { ref, onMounted, onActivated, onDeactivated, onUnmounted, watch, computed, nextTick } from 'vue';
import { usePageLifetime } from '../composables/usePageLifetime';
import { registerPageDiagnostics } from '../lib/pageDiagnostics';
import { supabase } from '../supabase';
import { authedFetch as authedFetchForPage, getAccessToken } from '../lib/authedFetch';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage.js';
import { slotSaveErrorMessage } from '../lib/scheduleDisplay.js';
import { dayLabel } from '../lib/calendarFormat';
import { isCourseSettled, isPaymentNoticeStatus } from '../lib/paymentStatus.js';
import {
  closedReason as effectiveClosedReason, courseHistoryReason, courseProgress, isActiveCourse, isLowRemaining, isMonthlyPaymentType, isPackageMember, isSessionPaymentLow,
  modalRemainingSessions, ownRemainingSessions, REPORT_STATUS_LABELS, ENDED_PENDING_LABEL, ENDED_REVIEW_LABEL, reviewReasonText, WAIVED_LABEL, coursePaymentBadge, coursePaymentStatusTone, shortPaymentLabel, closedPaymentState,
} from '../lib/courseMoneyState.js';
import { closeCourseNoRenew as runCloseCourseNoRenew } from '../lib/closeCourseNoRenew.js';
import { GRADES, SUBJECTS, getSubjectLabel as getSubjectText } from '../lib/constants';
import { getStudentCourseSubjectDisplayLabel } from '../lib/studentCourseSubjectDisplay.js';
import { guardianRoleLabel, lineBindingDisplay } from '../lib/guardianDisplay.js';
import { fetchSubjectOptions } from '../lib/subjectsApi';
import { useMonthlyRenewal, RENEW_NEED_PREVIEW_ALERT } from '../composables/course-management/useMonthlyRenewal';
import {
  estimateMonthlyRenewalCharge,
  courseUnitPrice,
  renewalSessionPrice,
} from '../lib/coursePricing';
import RenewalTimeFields from '../components/course-management/RenewalTimeFields.vue';
import { renewalAssignment, renewalTimeError, scheduleDisplayLines, submitRenewalBatch } from '../lib/renewalBatch';
import { formatRenewSuccessMessage } from '../lib/studentClassDisplay.js';
import {
  actionableGradeOptions,
  buildGradePromotionConfirmPayload,
  countActionableSelected,
  effectivePromotionExcluded,
  lockedByCohort,
  createGradePromotionIdempotencyKey,
  gradePromotionSuccessMessage,
  toggleGradePromotionExclude,
} from '../lib/gradePromotionUi.js';
import { courseBadgeSessionLabel, poolOverusedSessions, sharedPackageSummaries } from '../lib/courseBadgeDisplay.js';
import { fetchAllPages } from '../lib/pagedFetchAll';
import { fetchClassSessions } from '../lib/classSessionsApi.js';
import { studentUnfilledNav } from '../lib/learningUnfilledTarget.js';
import {
  buildStudentCourseSessionPreview,
  sessionDateKey,
  studentCourseSessionRowKey,
} from '../lib/studentCourseSessionDisplay.js';
import StudentCourseSessionRow from '../components/StudentCourseSessionRow.vue';
import { createUniversalClassSchedule } from '../lib/universalSchedulerApi';
import PackageRenewalHistory from '../components/course-management/PackageRenewalHistory.vue';
import { usePackageSessionChange } from '../composables/course-management/usePackageSessionChange.js';
import CourseEditForm from '../components/CourseEditForm.vue';
import CourseEditStatus from '../components/CourseEditStatus.vue';
import { Loader2 } from 'lucide-vue-next';
import { courseSaveResultTitle, billBehindFeeToast } from '../lib/coursePricing.js';
import { isLockedLessonCountError } from '../lib/courseEditability.js';
import { isAssignableTeacher } from '../lib/courseTeacherOptions.js';
import { usePartnerCampuses, useTeachingCampusEditPickers } from '../composables/usePartnerCampuses';
import UniversalClassScheduler from '../components/UniversalClassScheduler.vue';
import AccountingLedgerModal from '../components/AccountingLedgerModal.vue';
import IdentityLinkModal from '../components/students/IdentityLinkModal.vue';
import StudentLearningTimeline from '../components/students/StudentLearningTimeline.vue';
import EnrollmentConflictDecisionModal from '../components/EnrollmentConflictDecisionModal.vue';
import {
  buildForceOverrideFields,
  collectStudentCourses,
  findCourseForPurchase,
  normalizeActiveCourseConflicts,
  normalizeDuplicateConflicts,
} from '../lib/enrollmentConflictDecision';
import RenewMonthlyModal from '../components/course-management/RenewMonthlyModal.vue';
import MonthlyBatchRenewModal from '../components/course-management/MonthlyBatchRenewModal.vue';
import { RENEW_LESSONS_LABEL } from '../lib/courseIntent.js';
import ToastWithUndo from '../components/substitute/ToastWithUndo.vue';
import {
  buildCourseMgmtOpsNav,
  buildManualSessionNav,
  buildBindingManagementNav,
} from '../lib/authoritativeMutationRoutes.js';
import { Button } from '../components/ui/button';
import { CollapsibleGroup, FilterChip, PageHeader, SelectionBar, StatItem, StatStrip, StatusBadge, control, dataTable, factRow, pageShell, rowAction, surface, toneBadge, toneText } from '../components/ui/page';
import { Checkbox } from '../components/ui/checkbox';

// Course card class sets (template rollout slice 5): type sizes come from the template tokens so 字級 moves them.
const DATES_STATE = 'tw:mt-2.5 tw:flex tw:items-center tw:gap-2 tw:text-tpl-caption';
const CARD_NOTE = 'tw:mt-4 tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:rounded-lg tw:bg-muted tw:px-3 tw:py-2.5 tw:text-tpl-caption';
// One text colour per element: two colour classes do not merge (the later rule in the stylesheet wins), so the state line gets its colour where it is used.
const DATES_QUIET = 'tw:text-tpl-secondary';
import ActionMenu from '../components/ActionMenu.vue';
import { BookOpen, Building2, ChevronDown, ChevronRight, Download, FileUp, GraduationCap, Merge, Plus, RefreshCw, Search, SearchX, StickyNote, Trash2 } from 'lucide-vue-next';
import { Alert } from '../components/ui/alert';
import { Skeleton } from '../components/ui/skeleton';
import SchoolNameInput from '../components/SchoolNameInput.vue';
import SchoolMergePanel from '../components/SchoolMergePanel.vue';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '../components/ui/dialog';
import { Input } from '../components/ui/input';
import { Label } from '../components/ui/label';
import { Textarea } from '../components/ui/textarea';
import { trialTargetPayload } from '../lib/trialTarget.js';
import { fetchSiblings } from '../lib/studentSiblings.js';
import { trackedFetch as trackedFetchForPage } from '../lib/loadingBar';

const props = defineProps({
  branchId: [String, Number],
  initialStudentId: [String, Number],
  initialCourseId: [String, Number],
  initialStudentIntent: String,
  initialRenewals: Object,
  userRole: { type: String, default: '' },
  canOpenCourseSessions: { type: Boolean, default: false },
});
const emit = defineEmits(['navigate', 'clear-initial-student']);

// PRD v2 D2: every billing entry (pay, confirm a report, void, see the bill) opens the student billing panel in place.
const ledgerOpen = ref(false);
const ledgerStudentClassId = ref(null);
const openTuitionLedger = (course) => {
  if (!course?.id) return;
  ledgerStudentClassId.value = course.id;
  ledgerOpen.value = true;
};
const goToTuitionBilling = openTuitionLedger;

const goToCourseMgmtOps = (course, studentName = '') => {
  emit('navigate', {
    ...buildCourseMgmtOpsNav(course),
    studentName,
  });
};
const openStudentCourseSession = (course, sessionId) => {
  if (!props.canOpenCourseSessions) return;
  emit('navigate', { ...buildCourseMgmtOpsNav(course, { intent: 'lessons' }), sessionId });
};

// in-app #374: trial -> formal conversion lives only in Course Management's convert-trial modal.
const goToTrialConversion = (course) => {
  const name = students.value.find((s) => s.id === course?.student_id)?.name || '';
  emit('navigate', { ...buildCourseMgmtOpsNav(course, { intent: 'convert-trial' }), studentName: name });
};

const goToBindingManagement = (student) => {
  emit('navigate', buildBindingManagementNav({
    studentId: student?._laravelId ?? student?.id,
    studentName: student?.name || '',
  }));
};

// --- State ---
const subjectOptions = ref([...SUBJECTS]);
const students = ref([]);
const studentsLoading = ref(true);
// Header actions wrap on a phone (four of them, 字級 大 at 320) instead of pushing the page sideways.
const phoneAction = 'tw:max-md:min-w-0 tw:max-md:flex-[1_1_9rem] tw:max-md:h-auto tw:max-md:min-h-12 tw:max-md:whitespace-normal tw:max-md:py-2';
// Student table rows (PAGE_TEMPLATE §5). Under 1024px a row is a small grid (check | name | actions, as in BillList) and the header row shrinks to a select-all bar.
const gridCols = 'tw:max-md:grid-cols-[3rem_minmax(0,1fr)_2.75rem_2.75rem]! tw:max-md:gap-x-0! tw:max-md:px-0! tw:max-md:py-2! tw:max-md:gap-y-1! tw:md:max-lg:grid-cols-[3rem_repeat(4,minmax(0,1fr))]!';
const col = { select: 'tw:w-12 tw:px-0 tw:text-center' };
// The checkbox button is 44px (touch floor); the visible 20px box is drawn by ::before so it keeps the shared Checkbox look in every state.
const checkBox = "tw:relative tw:size-11 tw:rounded-lg tw:border-0 tw:bg-transparent tw:shadow-none tw:data-[state=checked]:border-transparent tw:data-[state=checked]:bg-transparent tw:data-[state=indeterminate]:border-transparent tw:data-[state=indeterminate]:bg-transparent tw:before:absolute tw:before:top-1/2 tw:before:left-1/2 tw:before:size-5 tw:before:-translate-x-1/2 tw:before:-translate-y-1/2 tw:before:rounded-[4px] tw:before:border tw:before:border-input tw:before:bg-card tw:before:content-[''] tw:data-[state=checked]:before:border-primary tw:data-[state=checked]:before:bg-primary tw:data-[state=indeterminate]:before:border-primary tw:data-[state=indeterminate]:before:bg-primary tw:[&>[data-slot=checkbox-indicator]]:relative tw:[&>[data-slot=checkbox-indicator]]:z-10";
const chipBase = 'tw:inline-flex tw:items-center tw:gap-1 tw:rounded-full tw:px-2.5 tw:py-0.5 tw:text-tpl-caption tw:whitespace-nowrap';
// 刪除學生 is last and danger (error prevention); the menu only picks, the existing handlers run.
const studentMenuGroups = [{ id: 'student', label: '', items: [{ id: 'edit', label: '編輯' }, { id: 'timeline', label: '學習檔案' }, { id: 'delete', label: '刪除學生', danger: true }] }];
const runStudentMenu = (id, student) => {
  // A portalled menu may finish selecting after the campus or roster changed.
  if (!students.value.includes(student) || (student.branch_id != null && Number(student.branch_id) !== Number(props.branchId))) return;
  if (id === 'edit') editStudent(student);
  else if (id === 'timeline') timelineStudent.value = student;
  else if (id === 'delete') deleteStudent(student);
};
const studentsLoaded = ref(false);
const studentsLoadError = ref('');
const pageLifetime = usePageLifetime();
const alert = (message) => { if (pageLifetime.active) window.alert(message); };
const confirm = (message) => pageLifetime.active && window.confirm(message);
const trackedFetch = pageLifetime.guardFetch(trackedFetchForPage);
const authedFetch = pageLifetime.guardFetch(authedFetchForPage);
let studentsRequestSequence = 0;
const branchStudentTotal = ref(0);
const studentCourses = ref({}); // { studentId: [courses] }
const studentCourseSessions = ref({}); // { studentClassId: SessionViewModel[] }
const studentCourseSessionsLoading = ref({}); // { studentId: boolean }
const studentCourseSessionsError = ref({}); // { studentId: string }
const teachers = ref([]);
const expandedId = ref(null);
const GRADE_TO_CLASS_ID = { P1:1,P2:2,P3:3,P4:4,P5:5,P6:6,J1:7,J2:8,J3:9,H1:10,H2:11,H3:12 };
const filters = ref({ search: '', grade: '', status: 'active' });
const selectedStudentIds = ref([]);
const showHistoricalCourses = ref(false);
const importInput = ref(null);

// Cross-campus identity bridge (director/super_admin API; no auto-merge).
const timelineStudent = ref(null); // #4928: student whose read-only 學習歷程 is open
const showIdentityModal = ref(false);
const identityQuery = ref('');
const identityStudents = ref([]);
const identityGroups = ref([]);
const selectedIdentityStudentIds = ref([]);
const identityAudit = ref([]);
const identityLoading = ref(false);
const identitySaving = ref(false);
const identityError = ref('');

// Student modal
const showStudentModal = ref(false);
const studentSaving = ref(false);
const studentSaveError = ref('');
const studentsPageActive = ref(true);
const studentEditorOpen = computed(() => showStudentModal.value && studentsPageActive.value);
const STUDENT_TOOL_DIALOG = 'tw:flex tw:max-h-[calc(100dvh-2rem)] tw:flex-col tw:gap-0 tw:p-0';
const STUDENT_TOOL_HEADER = 'tw:shrink-0 tw:border-b tw:border-border tw:px-4 tw:py-4 tw:sm:px-6';
const STUDENT_TOOL_BODY = 'tw:min-h-0 tw:space-y-4 tw:overflow-y-auto tw:overscroll-contain tw:px-4 tw:py-4 tw:sm:px-6';
const STUDENT_TOOL_FOOTER = 'tw:shrink-0 tw:flex-row tw:flex-wrap tw:justify-end tw:border-t tw:border-border tw:px-4 tw:py-3 tw:sm:px-6';
const STUDENT_EDITOR_INPUT = 'tw:h-11 tw:text-tpl-body!';
const STUDENT_EDITOR_SELECT = 'tw:h-11 tw:py-0! tw:leading-normal tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:text-tpl-body tw:text-foreground tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const editingStudentId = ref(null);
const schoolAuthToken = ref('');

const refreshSchoolAuthToken = async () => {
  try {
    const { data: { session: sess } } = await supabase.auth.getSession();
    schoolAuthToken.value = sess?.access_token || '';
  } catch {
    schoolAuthToken.value = '';
  }
};
const studentForm = ref({ name: '', grade: 'J1', phone: '', school: '', parent_name: '', parent_phone: '', status: 'active', notes: '', latest_payment_note: '' });

// LINE bindings (in edit modal)
const lineBindings = ref([]);
const canIssuePairingCode = ref(false);
const pairingStudent = ref(null);
function openPairing(student) {
  if (!pageLifetime.active || !studentsPageActive.value || pairingStudent.value || !isDirectorRole(props.userRole) || !student?.branch_id || Number(student.branch_id) !== Number(props.branchId)) return;
  pairingStudent.value = { id: student.id, name: student.name, branch_id: student.branch_id, campus_name: currentBranchName.value };
}
function closePairing() {
  const student = pairingStudent.value;
  pairingStudent.value = null;
  if (!pageLifetime.active || !student || !studentsPageActive.value || Number(student.branch_id) !== Number(props.branchId)) return;
  void loadStudents({ quiet: true });
  if (studentEditorOpen.value && student.id === editingStudentId.value) {
    void fetchLineBindings(student.id);
    void fetchGuardians(student.id, { prefill: false });
  }
}
watch(() => props.userRole, () => { pairingStudent.value = null; canIssuePairingCode.value = false; });
const lineBindingsLoading = ref(false);
const siblings = ref(null); // null = not known (loading or failed): the section stays hidden rather than say there are none
// null until the server confirms which contact editor owns these fields.
const multiGuardianEnabled = ref(null);
/** Edit + multi-guardian: guardians are SSOT — hide duplicate parent_name/phone editors. */
const showLegacyParentFields = computed(() => !editingStudentId.value || multiGuardianEnabled.value === false);
const guardians = ref([]);
// A guardian who only scanned a QR has no name or phone, so the registered parent still has to be shown (#1441).
const hasContactGuardian = computed(() => guardians.value.some((g) => g.source !== 'pairing_qr'));
const guardiansLoading = ref(false);
const guardianError = ref('');
const emptyGuardianForm = () => ({
  display_name: '',
  phone: '',
  role: 'father',
  is_primary: false,
});
const guardianForm = ref(emptyGuardianForm());

// Course modal
const showCourseModal = ref(false);
const editingCourseId = ref(null);
const courseEditorOpen = computed(() => showCourseModal.value && Boolean(editingCourseId.value) && studentsPageActive.value);
const courseEditSaving = ref(false);
const courseEditError = ref('');
const courseEditNeedsAdjustment = ref(false); // #6779: the save was refused for a lesson count that 合約／堂次調整 changes
const courseEditConflicts = ref([]); // conflicts of the last failed save, shown under the matching slot row (in-app #613)
const editingCourseFromLaravel = ref(false);
const editingCourseRaw = ref(null);
const editFormRef = ref(null);
const toastRef = ref(null);
const selectedStudent = ref(null);
const initialStudentFocusInFlight = ref(false);
const handledInitialFocusKey = ref(null);
const isLaravelCourse = (course) => (
  course?.data_source === 'laravel'
  || course?.branch_name != null
  || course?.room_name != null
  || course?.settlement_day != null
);
const courseFormSnapshot = ref('');
const courseFormDirty = computed(() => Boolean(courseEditorOpen.value && courseFormSnapshot.value && JSON.stringify(courseForm.value) !== courseFormSnapshot.value));
const courseForm = ref({
  subject: 'Math',
  teacher_id: '',
  class_type: 'one_on_one',
  rate_per_30min: 500,
  duration_hours: 2,
  payment_type: 'session',
  sessions_purchased: 8,
  settlement_day: null,
  monthly_sessions: null,
  day_of_week: 0,
  days_of_week: [],
  day_time_slots: [],
  start_time: '16:00',
  end_time: '18:00',
  first_class_date: '',
  teaching_campus_id: null,
  original_teaching_campus_id: null,
  room_id: null,
  memo: ''
});
const rooms = ref([]);
const { partnerCampuses, currentBranchName, loadPartnerCampuses } = usePartnerCampuses(() => props.branchId);
const {
  editTeachingCampusOptions,
  editRoomOptions,
  editTeacherOptions,
  partnerEditLoading,
} = useTeachingCampusEditPickers({
  getBranchId: () => props.branchId,
  form: courseForm,
  isOpen: () => courseEditorOpen.value,
  editingId: editingCourseId,
  editingCourseRaw,
  partnerCampuses,
  currentBranchName,
  baseTeachers: teachers,
  baseRooms: rooms,
});
const schedulerStudents = computed(() => (
  (students.value || []).map((s) => ({
    id: Number(s?._laravelId ?? s?.id ?? 0) || Number(s?.id ?? 0),
    name: s?.name || `#${s?.id ?? ''}`,
  })).filter((s) => Number.isFinite(s.id) && s.id > 0)
));
const selectedStudentSchedulerId = computed(() => {
  const raw = selectedStudent.value?._laravelId ?? selectedStudent.value?.id ?? '';
  const id = Number(raw);
  return Number.isFinite(id) && id > 0 ? id : '';
});

const dayOptions = [
  { value: 1, label: '一' }, { value: 2, label: '二' }, { value: 3, label: '三' },
  { value: 4, label: '四' }, { value: 5, label: '五' }, { value: 6, label: '六' }, { value: 7, label: '日' }
];
const settlementDayOptions = Array.from({ length: 31 }, (_, i) => i + 1);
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

// Grade promotion
const showGradePromotion = ref(false);
const showSchoolMerge = ref(false);

// Sessions modal
const showSessionsModal = ref(false);
const newBatch = ref({});
const tutoringEndDate = ref('');
const addSessionsSubmitting = ref(false);
const addSessionsError = ref('');
const addSessionCount = ref(8);
const addSessionPrice = ref(null);
const selectedCourse = ref(null);
const { history: packageHistory, reload: reloadHistory, submit: changePackage } = usePackageSessionChange(
  () => showSessionsModal.value ? selectedCourse.value : null, () => props.branchId, () => props.userRole);
const beginRenewalReview = useScopedConfirm(() => [props.branchId, props.userRole, showSessionsModal.value, selectedCourse.value?.id, newBatch.value]);
const addSessionStartDate = ref(ymdInTaipei());
const showRenewMonthlyModal = ref(false);
const renewMonthlyTargetCourse = ref(null);
const renewMonthlyForm = ref({});
const renewMonthlyPreviewRequestId = ref(0);
const renewMonthlySubmitting = ref(false);
const batchRenewStudent = ref(null);
const renewMonthlyWarnings = ref([]);
const monthlyRenewal = useMonthlyRenewal({
  form: renewMonthlyForm,
  warnings: renewMonthlyWarnings,
  previewRequestId: renewMonthlyPreviewRequestId,
  isModalOpen: () => showRenewMonthlyModal.value,
  currentCourseId: () => renewMonthlyTargetCourse.value?.id,
});

function loadRenewMonthlyPreview(endDate = '') {
  const course = renewMonthlyTargetCourse.value;
  if (!course?.id) return;
  return monthlyRenewal.loadPreview(course, endDate);
}

// --- Monthly Invoice Modal ---

// Duplicate course intercept modal
const showDuplicateInterceptModal = ref(false);
const duplicateConflicts = ref([]);
const interceptPendingStudent = ref(null);
const interceptOriginalPayload = ref(null);
const interceptPendingClassType = ref('');
const forceSubmitting = ref(false);

// Quick add session moved to course-mgmt (authoritative scheduling ops)
// #4150: label, tone and next action come from the shared payment state.
const paymentStatusButtonLabel = (course) => coursePaymentBadge(course).label;
// Chip text: long billing sentences shorten through the one helper; the full sentence stays in title / aria-label.
const paymentStatusChipText = (course) => shortPaymentLabel(paymentStatusButtonLabel(course));
// Role-less chip: aria-label would be ignored, so a shortened chip carries the full sentence as visually hidden text.
const paymentChipIsShort = (course) => paymentStatusChipText(course) !== paymentStatusButtonLabel(course);
const paymentNextActionLabel = (course) => {
  if (isCourseSettled(course) === null) return '';
  return {
    none: '', report_payment: '登記繳費回報', view_report: `查看「${REPORT_STATUS_LABELS.pending}」`,
  }[coursePaymentBadge(course).nextAction] ?? '前往帳務中心';
};
const isTutoringCourse = (course) => course?.class_type === 'tutoring';
const isTrialCourse = (course) => course?.class_type === 'trial';
const isTutoringBillingAnomaly = (course) => isTutoringCourse(course) && course?.tutoring_billing_anomaly === true;
const shouldShowPaymentAction = (course) => !isTutoringCourse(course);
const paymentStatusHelpTitle = (course) => {
  if (isTutoringBillingAnomaly(course)) return '輔導課不應產生付款義務；帳務資料需由主任檢查。';
  if (isTutoringCourse(course)) return '無須繳費；輔導課不產生付款義務。';
  return `${paymentStatusButtonLabel(course)}；付款狀態不可直接操作，請使用「${paymentNextActionLabel(course)}」`;
};

// --- Helpers ---
const getGradeLabel = (val) => GRADES.find(g => g.value === val)?.label || val;
const getSubjectLabel = (val) => getSubjectText(val);
// #4991 step 4a: the same unit price (and unit) the bill is priced with, from the server.
const unitPriceDisplay = (c) => {
  const { price, unit } = courseUnitPrice(c);
  return `$${isTutoringCourse(c) ? 0 : price}${unit === 'hour' ? '／小時' : '／堂'}`;
};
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
    parts.push(`金額 $${Number(summary.amount).toLocaleString('zh-TW')}`);
  }
  if (summary.account_last5) parts.push(`後5碼 ${summary.account_last5}`);
  if (summary.note) parts.push(`備註 ${summary.note}`);
  if (summary.status === 'pending') parts.push(REPORT_STATUS_LABELS.pending);
  return parts.join(' · ') || '已有繳費回報';
};
const scheduleTimeRange = (course) => {
  const start = course?.start_time;
  if (!start) return '';
  const end = computeEndTime(start, Number(course?.duration_hours) || 2) || course?.end_time;
  return `${start}~${end}`;
};

const scheduleDisplay = (course) => {
  const lines = scheduleDisplayLines(course);
  if (lines.length > 0) {
    return lines.join('、');
  }
  const legacyDay = course?.day_of_week ? dayLabel(course.day_of_week) : '';
  const daysText = (course?.days_of_week || []).map((d) => dayLabel(d)).join(' ') || legacyDay;
  const range = scheduleTimeRange(course);
  return `${daysText} ${range}`.trim();
};

const renewalScheduleLabel = computed(() => {
  const course = selectedCourse.value;
  if (course?.scheduling_policy === 'manual_occurrence') return '逐堂安排';
  return hasCourseSchedule(course) ? scheduleDisplay(course) : '未排定固定時段';
});

const parseCourseNumber = (value) => {
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
};
// in-app #427: history is the server's verdict (StudentClassActivity), the same one behind the 「已有進行中課程」 prompt.
const isHistoryCourseByReason = (course) => courseHistoryReason(course) !== null;
// Display tier only (#3731): unrecorded, 待對帳 and 確認不收 history hides until 顯示已結業; other closures stay as 歷史 chips.
const isHistoricalCourse = (course) => isHistoryCourseByReason(course)
  && (!course?.closed_reason || ['settled_pending', 'waived'].includes(courseHistoryReason(course)));
const getActiveStudentCourses = (id) => getStudentAllCourses(id).filter((c) => !isHistoryCourseByReason(c));
/** Active, billable monthly courses: what the one-dialog 月結續報 offers. */
const renewableMonthly = (courses) => courses.filter((c) => (
  !isHistoryCourseByReason(c)
  && isMonthlyPaymentType(c)
  && !isTutoringCourse(c)
  && !isTrialCourse(c)
  && String(c?.status || '').toLowerCase() !== 'inactive'
));
const getRenewableMonthlyCourses = (id) => renewableMonthly(getStudentAllCourses(id));
const openBatchRenew = (student) => { batchRenewStudent.value = student; };
// in-app #462: every active monthly course of this campus in one renewal pass (same modal, same per-course endpoints).
// Built from its own branch-scoped snapshot of the campus course load: not the (search/grade/status-filtered)
// student list, and not studentCourses, which an expanded row refills with that student's other-campus courses.
const campusRenewOpen = ref(false);
const campusCourseMap = ref({});
const campusRenewCourses = computed(() => Object.values(campusCourseMap.value).flatMap(renewableMonthly));
const getHistoryStudentCourses = (id) => {
  // History is a detail disclosure inside an expanded student, so it must remain
  // available even when the top-level list is showing active courses only.
  return getStudentAllCourses(id).filter(isHistoryCourseByReason);
};
const getStudentHistoryCourseCount = (id) => (
  getStudentAllCourses(id).filter(isHistoryCourseByReason).length
);
const selectedCourseIdByStudent = ref(new Map());
const hasCourseSchedule = (course) => (
  scheduleDisplayLines(course).length > 0
  || (Array.isArray(course?.days_of_week) && course.days_of_week.length > 0)
  || Boolean(course?.day_of_week)
);
const isCourseNeedsAttention = (course) => {
  const paymentStatus = String(course?.payment_status || '').toLowerCase();
  const courseStatus = String(course?.status || '').toLowerCase();
  return isSessionPaymentLow(course)
    || isTutoringBillingAnomaly(course)
    || (!isTutoringCourse(course) && isPaymentNoticeStatus(paymentStatus))
    || courseStatus === 'inactive'
    || !course?.teacher_name
    || !hasCourseSchedule(course)
    || !course?.branch_name
    || !course?.room_name;
};
const getCourseAttentionLabel = (course) => {
  if (isTutoringBillingAnomaly(course)) return '帳務資料需修正';
  if (isSessionPaymentLow(course)) return '需要續報';
  const paymentStatus = String(course?.payment_status || '').toLowerCase();
  if (!isTutoringCourse(course) && isPaymentNoticeStatus(paymentStatus)) return '付款待確認';
  if (String(course?.status || '').toLowerCase() === 'inactive') return '已暫停';
  if (!course?.teacher_name || !hasCourseSchedule(course) || !course?.branch_name || !course?.room_name) {
    return '資料待確認';
  }
  return '進行中';
};
const getCoursePrimaryAction = (course) => {
  if (isTutoringBillingAnomaly(course)) {
    return {
      key: 'payment',
      icon: 'receipt_long',
      label: '查看帳務資料',
      title: '先核對輔導課帳務資料',
      description: '輔導課無須繳費，請由主任核對帳務異常。',
      tone: 'warning',
    };
  }
  if (isSessionPaymentLow(course)) {
    return {
      key: 'renew',
      icon: 'add_circle',
      label: isTutoringCourse(course) ? '延續輔導課' : RENEW_LESSONS_LABEL,
      title: '先處理課程續報',
      description: isPackageMember(course)
        ? '請核對上方共用方案摘要，再處理方案續報。'
        : `剩餘 ${ownRemainingSessions(course)} 堂，先補充堂數可避免後續排課中斷。`,
      tone: 'warning',
    };
  }
  const paymentStatus = String(course?.payment_status || '').toLowerCase();
  if (!isTutoringCourse(course) && isPaymentNoticeStatus(paymentStatus)) {
    return {
      key: 'payment',
      icon: 'receipt_long',
      label: '查看繳費資訊',
      title: '先確認付款狀態',
      description: '付款狀態尚未確認，先查看繳費資訊再進行後續處理。',
      tone: 'warning',
    };
  }
  if (String(course?.status || '').toLowerCase() === 'inactive') {
    return {
      key: 'edit',
      icon: 'pause_circle',
      label: '查看課程設定',
      title: '先確認課程狀態',
      description: '這門課目前已暫停，請查看課程設定。',
      tone: 'warning',
    };
  }
  if (!course?.teacher_name || !hasCourseSchedule(course) || !course?.branch_name || !course?.room_name) {
    return {
      key: 'edit',
      icon: 'fact_check',
      label: '補齊課程資料',
      title: '先補齊課程資料',
      description: '老師、時段或地點尚未完整，請補齊後再安排後續工作。',
      tone: 'warning',
    };
  }
  return {
    key: 'edit',
    icon: 'edit',
    label: '編輯課程',
    title: '課程資料已齊全',
    description: '目前沒有待處理提醒；需要調整時可編輯課程。',
    tone: 'primary',
  };
};
const openCoursePrimaryAction = (course, studentName = '') => {
  const action = getCoursePrimaryAction(course);
  if (action.key === 'renew') return openAddSessionsForCourse(course);
  if (action.key === 'payment') return goToTuitionBilling(course);
  return editCourse(course);
};
const getCourseProgressSummary = (course) => {
  if (isPackageMember(course)) return '共用方案 · 上課日期見明細';
  const progress = courseProgress(course);
  if (progress) return `剩餘 ${progress.remaining} / ${progress.total} 堂`;
  if (isMonthlyPaymentType(course)) {
    const monthlySessions = parseCourseNumber(course?.monthly_sessions);
    return monthlySessions ? `月結 · 每月 ${monthlySessions} 堂` : '月結課程';
  }
  return '堂數待確認';
};
const getStudentCourseAttentionCount = (studentId) => (
  getActiveStudentCourses(studentId).filter(isCourseNeedsAttention).length
);
const restoreTableScroll = (scrollWrap, scrollLeft) => {
  if (!scrollWrap) return;
  nextTick(() => {
    scrollWrap.scrollLeft = scrollLeft;
    if (typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(() => { scrollWrap.scrollLeft = scrollLeft; });
    }
  });
};
const getFocusedStudentCourse = (studentId) => {
  const activeCourses = getActiveStudentCourses(studentId);
  if (!activeCourses.length) return null;
  const selectedId = selectedCourseIdByStudent.value.get(studentId);
  return activeCourses.find((course) => String(course.id) === String(selectedId))
    || activeCourses.find(isCourseNeedsAttention)
    || activeCourses[0];
};
// in-app 621 / 628: the workspace shows only the course picked in the overview list, not every course at once.
const getWorkspaceStudentCourses = (studentId) => {
  const focused = getFocusedStudentCourse(studentId);
  return focused ? [focused] : [];
};
const selectStudentCourse = (studentId, courseId, event) => {
  const scrollWrap = event?.currentTarget?.closest?.('.table-scroll-wrap');
  const scrollLeft = scrollWrap?.scrollLeft ?? 0;
  const selected = new Map(selectedCourseIdByStudent.value);
  selected.set(studentId, courseId);
  selectedCourseIdByStudent.value = selected;
  restoreTableScroll(scrollWrap, scrollLeft);
};
const expandedHistoryCourses = ref(new Set());
const toggleHistoryCourses = (studentId) => {
  const s = new Set(expandedHistoryCourses.value);
  if (s.has(studentId)) s.delete(studentId);
  else s.add(studentId);
  expandedHistoryCourses.value = s;
};

const canCloseCourse = (course) => {
  return ['session', 'monthly'].includes(String(course?.payment_type || '').toLowerCase())
    && String(course?.status || '').toLowerCase() !== 'inactive'
    && course?.closed_reason !== 'settled_pending';
};

// Opening another student or picking another course drops a pending 結案, also when the director comes back to the first one.
const beginCloseCourse = useScopedConfirm(() => [props.branchId, props.userRole, expandedId.value, selectedCourseIdByStudent.value]);
async function closeCourseNoRenew(course, studentName) {
  const { ask, owns } = beginCloseCourse();
  return runCloseCourseNoRenew({
    course, studentName, getRemainingSessions: ownRemainingSessions,
    getSubjectLabel, isCourseSettled, reloadCourses: loadAllStudentCourses, owns,
    confirmImpl: (message, opts) => ask({ message, ...opts }),
  });
}

const getStudentAllCourses = (id) => studentCourses.value[id] || [];
const getStudentCourseSessions = (course) => (
  studentCourseSessions.value[String(course?.id ?? '')] || []
);
const isStudentCourseSessionsLoading = (studentId) => Boolean(studentCourseSessionsLoading.value[String(studentId)]);
const studentCourseSessionsLoadError = (studentId) => studentCourseSessionsError.value[String(studentId)] || '';
const studentCourseDateKey = (studentId, course) => sessionDateKey(studentId, course?.id);
const isStudentCourseDatesExpanded = (studentId, course) => expandedCourseDateKeys.value.has(studentCourseDateKey(studentId, course));
const studentCourseSessionPreview = (studentId, course) => buildStudentCourseSessionPreview(
  getStudentCourseSessions(course),
  isStudentCourseDatesExpanded(studentId, course),
);
const studentCourseDateSummary = (course) => {
  const total = getStudentCourseSessions(course).length;
  return total > 0 ? `${total} 堂` : '尚無已載入堂次';
};
const getStudentCourseDateContracts = (studentId) => [
  ...getActiveStudentCourses(studentId),
  ...getHistoryStudentCourses(studentId),
];
const hasExpandableStudentCourseDates = (studentId) => getStudentCourseDateContracts(studentId)
  .some((course) => studentCourseSessionPreview(studentId, course).overflow > 0);
const areAllStudentCourseDatesExpanded = (studentId) => {
  const expandable = getStudentCourseDateContracts(studentId)
    .filter((course) => getStudentCourseSessions(course).length > 3);
  return expandable.length > 0 && expandable.every((course) => isStudentCourseDatesExpanded(studentId, course));
};
const toggleStudentCourseDates = (studentId, course) => {
  const key = studentCourseDateKey(studentId, course);
  const next = new Set(expandedCourseDateKeys.value);
  if (next.has(key)) next.delete(key);
  else next.add(key);
  expandedCourseDateKeys.value = next;
};
const toggleAllStudentCourseDates = (studentId) => {
  const contracts = getStudentCourseDateContracts(studentId);
  const shouldExpand = !areAllStudentCourseDatesExpanded(studentId);
  const next = new Set(expandedCourseDateKeys.value);
  contracts.forEach((course) => {
    if (getStudentCourseSessions(course).length <= 3) return;
    const key = studentCourseDateKey(studentId, course);
    if (shouldExpand) next.add(key);
    else next.delete(key);
  });
  expandedCourseDateKeys.value = next;
};
const expandedCourseDateKeys = ref(new Set());
const getStudentCourses = (id) => {
  const all = getStudentAllCourses(id);
  if (showHistoricalCourses.value) return all;
  return all.filter((course) => !isHistoricalCourse(course));
};
// Row chips show active contracts only; history folds into one 「+N 歷史」 chip (in-app #448).
const getStudentRowChipCourses = (id) => getStudentCourses(id).filter((c) => !isHistoryCourseByReason(c));
const getStudentRowHistoryCount = (id) => getStudentCourses(id).filter(isHistoryCourseByReason).length;
const getStudentCourseCount = (id) => getStudentCourses(id).length;
const studentStatusLabel = (s) => ({ active: '在學中', graduated: '已畢業', paused: '暫停中', transferred: '已轉校' }[s] || s);
const getLaravelStudentId = (student) => {
  const id = Number(student?._laravelId ?? student?.id ?? 0);
  return Number.isFinite(id) && id > 0 ? id : null;
};
const displayStudents = computed(() => students.value);
const hasStudentBranch = computed(() => Number(props.branchId) > 0);
const hasStudentFilters = computed(() => Boolean(
  String(filters.value.search || '').trim()
  || filters.value.grade
  || filters.value.status !== 'active'
));
const visibleStudentLaravelIds = computed(() => displayStudents.value.map(getLaravelStudentId).filter(id => id != null));
const selectedStudentCount = computed(() => selectedStudentIds.value.length);
const hasSelectedStudents = computed(() => selectedStudentCount.value > 0);
const allVisibleSelected = computed(() =>
  visibleStudentLaravelIds.value.length > 0
  && visibleStudentLaravelIds.value.every(id => selectedStudentIds.value.includes(id))
);
const isStudentSelected = (student) => {
  const id = getLaravelStudentId(student);
  return id != null && selectedStudentIds.value.includes(id);
};
const toggleStudentSelection = (student, checked) => {
  const id = getLaravelStudentId(student);
  if (!id) return;
  if (checked) {
    if (!selectedStudentIds.value.includes(id)) {
      selectedStudentIds.value = [...selectedStudentIds.value, id];
    }
    return;
  }
  selectedStudentIds.value = selectedStudentIds.value.filter(v => v !== id);
};
const toggleSelectAllStudents = (checked) => {
  selectedStudentIds.value = checked ? [...visibleStudentLaravelIds.value] : [];
};
const clearSelectedStudents = () => {
  selectedStudentIds.value = [];
};
const toggleHistoricalCourses = () => {
  showHistoricalCourses.value = !showHistoricalCourses.value;
};
const clearStudentFilters = () => {
  filters.value = { search: '', grade: '', status: 'active' };
  loadStudents();
};
const syncSelectedStudentIdsWithCurrentList = () => {
  const visible = new Set(visibleStudentLaravelIds.value);
  selectedStudentIds.value = selectedStudentIds.value.filter(id => visible.has(id));
};

// Grade promotion — canonical API (in-app #297 Phase A); no browser Supabase mutate / no course Stop.
const gradePromotionRows = ref([]);
const gradePromotionLoading = ref(false);
const gradePromotionConfirming = ref(false);
const gradePromotionError = ref('');
const gradePromotionAdminDate = ref('');
const gradePromotionSeasonYear = ref(null);
const gradePromotionExcluded = ref(new Set());
const gradePromotionIdempotencyKey = ref('');

const promotionPreview = computed(() => gradePromotionRows.value);

// in-app #360: optional cohort — promote only the chosen current grades.
const gradePromotionGrades = ref([]);
const gradePromotionGradeOptions = computed(() => actionableGradeOptions(promotionPreview.value));
function toggleGradePromotionGrade(grade) {
  const next = gradePromotionGrades.value.includes(grade)
    ? gradePromotionGrades.value.filter((g) => g !== grade)
    : [...gradePromotionGrades.value, grade];
  gradePromotionGrades.value = next;
}
const gradePromotionEffectiveExcluded = computed(() => effectivePromotionExcluded(
  promotionPreview.value, gradePromotionExcluded.value, gradePromotionGrades.value
));

const gradePromotionActionableSelectedCount = computed(() => countActionableSelected(
  promotionPreview.value,
  gradePromotionEffectiveExcluded.value
));

function closeGradePromotion() {
  showGradePromotion.value = false;
  gradePromotionError.value = '';
}

function onGradePromotionExcludeChange(studentId, checked) {
  gradePromotionExcluded.value = toggleGradePromotionExclude(
    gradePromotionExcluded.value,
    studentId,
    checked
  );
}

async function openGradePromotion() {
  showGradePromotion.value = true;
  gradePromotionLoading.value = true;
  gradePromotionError.value = '';
  gradePromotionRows.value = [];
  gradePromotionExcluded.value = new Set();
  gradePromotionGrades.value = [];
  gradePromotionIdempotencyKey.value = createGradePromotionIdempotencyKey();
  try {
    const token = await getAccessToken();
    if (!token || !props.branchId) {
      gradePromotionError.value = '無法取得登入或分校';
      return;
    }
    const params = new URLSearchParams({ branch_id: String(props.branchId) });
    const res = await authedFetch(`/api/v1/grade-promotions/preview?${params}`, {
      headers: { Accept: 'application/json' },
    }, token);
    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      gradePromotionError.value = json?.message || '預覽載入失敗';
      return;
    }
    gradePromotionAdminDate.value = json.admin_date || '';
    gradePromotionSeasonYear.value = json.season_year ?? null;
    gradePromotionRows.value = Array.isArray(json.data) ? json.data : [];
  } catch {
    gradePromotionError.value = '預覽載入失敗';
  } finally {
    gradePromotionLoading.value = false;
  }
}

const executeGradePromotion = async () => {
  const count = gradePromotionActionableSelectedCount.value;
  if (count <= 0) return;
  if (!confirm(`確定將 ${count} 位學生年級升級？此操作會寫入伺服器批次紀錄。`)) return;
  gradePromotionConfirming.value = true;
  gradePromotionError.value = '';
  try {
    const token = await getAccessToken();
    if (!token) {
      gradePromotionError.value = '未登入';
      return;
    }
    const res = await authedFetch('/api/v1/grade-promotions/confirm', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
      body: JSON.stringify(buildGradePromotionConfirmPayload({
        branchId: props.branchId,
        seasonYear: gradePromotionSeasonYear.value,
        idempotencyKey: gradePromotionIdempotencyKey.value,
        // Manual unticks only: the server re-applies onlyGrades to a fresh preview (#3758).
        excludeStudentIds: gradePromotionExcluded.value,
        onlyGrades: gradePromotionGrades.value,
      })),
    }, token);
    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      const msg = json?.message
        || Object.values(json?.errors || {}).flat()?.[0]
        || '升級失敗';
      gradePromotionError.value = String(msg);
      return;
    }
    showGradePromotion.value = false;
    alert(gradePromotionSuccessMessage(json, count));
    loadStudents();
  } catch {
    gradePromotionError.value = '升級失敗';
  } finally {
    gradePromotionConfirming.value = false;
  }
};

// --- Data Loading ---
const loadBranchStudentTotal = async () => {
  const branchId = Number(props.branchId);
  if (!branchId) {
    branchStudentTotal.value = 0;
    return;
  }

  try {
    const token = await getAccessToken();
    if (!pageLifetime.active) return;
    if (token) {
      const res = await authedFetch(`/api/v1/students?branch_id=${branchId}&per_page=1`, {
        headers: {}
      }, token);
      if (res.ok) {
        const json = await res.json();
        const total = Number(json?.total);
        if (!Number.isNaN(total) && Number(props.branchId) === branchId) {
          branchStudentTotal.value = total;
          return;
        }
      }
    }
  } catch (_) {}

  if (!pageLifetime.active) return;
  try {
    const { data } = await supabase.from('students').select('*').eq('branch_id', branchId);
    if (Number(props.branchId) === branchId) {
      branchStudentTotal.value = Array.isArray(data) ? data.length : 0;
    }
  } catch (_) {
    if (Number(props.branchId) === branchId) {
      branchStudentTotal.value = 0;
    }
  }
};

const normalizeStudentRow = (student) => ({
  ...student,
  rfid: student.rfid ?? student.RFID ?? '',
  _laravelId: student.id,
});

const loadStudents = async ({ quiet = false } = {}) => {
  if (!pageLifetime.active) return;
  const requestSequence = ++studentsRequestSequence;
  if (!quiet) studentsLoading.value = true;
  studentsLoadError.value = '';
  try {
    if (!props.branchId) {
      branchStudentTotal.value = 0;
      selectedStudentIds.value = [];
      students.value = [];
      studentsLoaded.value = true;
      return;
    }
    loadBranchStudentTotal();
    let studentResponseReceived = false;
    try {
      const token = await getAccessToken();
      if (!pageLifetime.active || requestSequence !== studentsRequestSequence) return;
      if (token) {
        const params = new URLSearchParams({
          branch_id: String(props.branchId)
        });
        if (filters.value.search?.trim()) params.set('search', filters.value.search);
        if (filters.value.status) params.set('status', filters.value.status || '');
        if (filters.value.grade && GRADE_TO_CLASS_ID[filters.value.grade]) params.set('class_id', GRADE_TO_CLASS_ID[filters.value.grade]);
        const { data: arr } = await fetchAllPages(`/api/v1/students?${params}`, token, {
          perPage: 500,
          fetcher: pageLifetime.guardFetch(async (url, init) => {
            const res = await authedFetch(url, init, token);
            if (res.ok) studentResponseReceived = true;
            return res;
          }),
        });
        if (requestSequence !== studentsRequestSequence) return;
        students.value = arr.map(normalizeStudentRow);
        syncSelectedStudentIdsWithCurrentList();
        studentsLoaded.value = true;
        return;
      }
    } catch (error) {
      // A successful first response starts a paginated contract. A missing or
      // malformed page must not become a successful, truncated fallback list.
      if (studentResponseReceived) throw error;
    }

    if (!pageLifetime.active || requestSequence !== studentsRequestSequence) return;
    // The compatibility client reads the same /v1/students rows, including IDs and cards.
    let query = supabase.from('students').select('*').eq('branch_id', props.branchId).eq('per_page', 500);
    if (filters.value.search?.trim()) query = query.eq('search', filters.value.search);
    if (filters.value.grade && GRADE_TO_CLASS_ID[filters.value.grade]) query = query.eq('class_id', GRADE_TO_CLASS_ID[filters.value.grade]);
    if (filters.value.status) query = query.eq('status', filters.value.status);
    query = query.order('name');
    const { data, error } = await query;
    if (error) throw error;
    // The compatibility adapter drops pagination metadata. A full page cannot
    // prove completeness, so let the user retry rather than silently truncate.
    if (!Array.isArray(data) || data.length >= 500) throw new Error('Incomplete fallback student list');
    if (requestSequence !== studentsRequestSequence) return;
    students.value = data.map(normalizeStudentRow);
    syncSelectedStudentIdsWithCurrentList();
    studentsLoaded.value = true;
  } catch (error) {
    if (requestSequence === studentsRequestSequence) {
      studentsLoadError.value = '請檢查網路連線後再試。';
      console.warn('StudentsList: failed to load students', error);
    }
  } finally {
    if (requestSequence === studentsRequestSequence) studentsLoading.value = false;
  }
};

const loadTeachers = async () => {
  try {
    const token = await getAccessToken();
    if (!pageLifetime.active) return;
    if (!token) { teachers.value = []; return; }
    const branch = Number(props.branchId || 0);
    const params = new URLSearchParams({ per_page: 'all' });
    if (branch > 0) params.set('branch_id', String(branch));
    const res = await authedFetch(`/api/v1/teachers?${params.toString()}`, {
      headers: { 'Accept': 'application/json' }
    }, token);
    const data = await res.json().catch(() => ({}));
    const list = Array.isArray(data) ? data : (data?.data ?? []);
    const normalized = list
      .filter(isAssignableTeacher)
      .map((t) => {
        const id = Number(t?.id ?? 0);
        if (!Number.isFinite(id) || id <= 0) return null;
        const branchIds = Array.isArray(t?.branch_ids)
          ? t.branch_ids.map((idValue) => Number(idValue)).filter((idValue) => Number.isFinite(idValue) && idValue > 0)
          : [];
        const displayName = String(
          t?.name
          || t?.Name
          || t?.T_Name
          || t?.username
          || t?.LoginName
          || ''
        ).trim();
        return {
          id,
          name: displayName,
          Name: displayName,
          T_Name: t?.T_Name || '',
          username: t?.username || '',
          LoginName: t?.LoginName || '',
          branch_ids: branchIds,
          branch_id: Number(t?.branch_id || 0) || null,
        };
      })
      .filter(Boolean);
    teachers.value = branch > 0
      ? normalized.filter((t) => (t.branch_ids || []).includes(branch) || Number(t.branch_id || 0) === branch)
      : normalized;
  } catch (_) {
    teachers.value = [];
  }
};

const loadStudentCourseSessions = async (studentId, courses = getStudentAllCourses(studentId)) => {
  const ids = courses
    .map((course) => Number(course?.id ?? course?.ID ?? 0))
    .filter((id) => Number.isSafeInteger(id) && id > 0);
  const studentKey = String(studentId);
  if (!ids.length) {
    studentCourseSessionsLoading.value = { ...studentCourseSessionsLoading.value, [studentKey]: false };
    return;
  }

  studentCourseSessionsLoading.value = { ...studentCourseSessionsLoading.value, [studentKey]: true };
  studentCourseSessionsError.value = { ...studentCourseSessionsError.value, [studentKey]: '' };
  try {
    const token = await getAccessToken();
    if (!pageLifetime.active) return;
    if (!token) throw new Error('登入狀態已過期，請重新登入');

    // One batched canonical read for the expanded student's contracts. The
    // response is keyed by StudentClassID so same-subject contracts never mix.
    const response = await fetchClassSessions({
      token,
      branchId: props.branchId,
      studentClassIds: ids,
      perPage: 2000,
      excludeHistoryFuture: true,
    });
    const next = { ...studentCourseSessions.value };
    ids.forEach((id) => {
      next[String(id)] = Array.isArray(response?.byClass?.[String(id)])
        ? response.byClass[String(id)]
        : [];
    });
    studentCourseSessions.value = next;
  } catch (error) {
    studentCourseSessionsError.value = {
      ...studentCourseSessionsError.value,
      [studentKey]: error?.message || '上課日期暫時無法載入',
    };
  } finally {
    studentCourseSessionsLoading.value = { ...studentCourseSessionsLoading.value, [studentKey]: false };
  }
};

const retryLoadStudentCourseSessions = (studentId) => loadStudentCourseSessions(
  studentId,
  getStudentAllCourses(studentId),
);

const loadStudentCourses = async (studentId) => {
  const student = students.value.find(s => s.id === studentId);
  const laravelId = student?._laravelId ?? studentId;
  try {
    const token = await getAccessToken();
    if (!pageLifetime.active) return;
    if (token) {
      const { data: arr } = await fetchAllPages(`/api/v1/student-classes?student_id=${laravelId}`, token, {
        perPage: 100,
        fetcher: pageLifetime.guardFetch((url, options) => authedFetch(url, { ...options, credentials: 'include' }, token)),
      });
      const courses = arr.map(c => ({
        id: c.id,
        student_id: studentId,
        subject: c.subject,
        subject_name: c.subject_name ?? null,
        teacher_id: c.teacher_id,
        teacher_name: c.teacher_name,
        class_type: c.class_type,
        tutoring_billing_anomaly: c.tutoring_billing_anomaly === true,
        tutoring_billing_anomaly_reasons: c.tutoring_billing_anomaly_reasons || [],
        payment_status: c.payment_status ?? null,
        billing_verdict: c.billing_verdict ?? null,
        ScheduleMode: c.ScheduleMode ?? c.schedule_mode ?? null,
        monthly_payment: c.monthly_payment ?? null,
        rate_per_30min: c.rate_per_30min,
        current_unit_price: c.current_unit_price ?? null,
        current_unit_price_unit: c.current_unit_price_unit ?? null,
        current_unit_price_source: c.current_unit_price_source ?? null,
        agreed_renewal_price: c.agreed_renewal_price ?? null,
        duration_hours: c.duration_hours,
        payment_type: c.payment_type,
        end_date: c.end_date || (c.EndDate ? String(c.EndDate).slice(0, 10) : ''),
        sessions_purchased: c.sessions_purchased,
        remaining_sessions: c.remaining_sessions ?? c.RemainingSessions ?? null,
        sessions_used: c.sessions_used ?? c.UsedSessions ?? null,
        start_time: c.start_time,
        end_time: c.end_time,
        scheduling_policy: c.scheduling_policy,
        days_of_week: c.days_of_week,
        day_time_slots: c.day_time_slots,
        day_of_week: c.day_of_week,
        first_class_date: c.first_class_date,
        branch_id: c.branch_id,
        student_campus_id: Number(c.student?.CampusID) || null,
        branch_name: c.branch_name,
        teaching_campus_id: c.teaching_campus_id ? Number(c.teaching_campus_id) : null,
        room_name: c.room_name,
        room_id: c.room_id,
        trial_target_class_type: c.trial_target_class_type ?? null,
        settlement_day: c.settlement_day,
        monthly_sessions: c.monthly_sessions,
        memo: c.memo ?? c.Memo,
        PackageID: c.PackageID ?? c.package_id ?? null,
        PackageName: c.PackageName ?? c.package_name ?? null,
        package_remaining_sessions: c.package_remaining_sessions ?? null,
        package_total_sessions: c.package_total_sessions ?? null,
        package_used_sessions: c.package_used_sessions ?? null,
        package_future_planned_sessions: c.package_future_planned_sessions ?? 0,
        package_overage_sessions: c.package_overage_sessions ?? 0,
        package_renewal_warning: c.package_renewal_warning ?? false,
        package_renewal_message: c.package_renewal_message ?? null,
        status: c.status ?? null,
        closed_reason: c.closed_reason ?? null,
        history_reason: c.history_reason ?? null,
        is_active_course: c.is_active_course ?? null,
        paid_at: c.paid_at ?? null,
        last_paid_at: c.last_paid_at ?? null,
        Charge: c.Charge ?? c.charge ?? 0,
        TotalHours: c.TotalHours ?? c.total_hours ?? null,
        Rate: c.Rate ?? null,
        rate_unit: c.rate_unit ?? null,
        charge: c.charge ?? c.Charge ?? 0,
        data_source: 'laravel'
      }));
      studentCourses.value = { ...studentCourses.value, [studentId]: courses };
      await loadStudentCourseSessions(studentId, courses);
      return;
    }
  } catch (_) {}
  if (!pageLifetime.active) return;
  const { data } = await supabase
    .from('student-classes')
    .select('*, teacher:profiles(username)')
    .eq('student_id', studentId);

  const courses = (data || []).map(c => ({
    ...c,
    teacher_name: c.teacher?.username || '',
    data_source: 'supabase',
    _noncanonical: true
  }));
  studentCourses.value = { ...studentCourses.value, [studentId]: courses };
  await loadStudentCourseSessions(studentId, courses);
};

const loadAllStudentCourses = async () => {
  campusCourseMap.value = {};
  if (!props.branchId) {
    studentCourses.value = {};
    return;
  }
  try {
    const token = await getAccessToken();
    if (!pageLifetime.active) return;
    if (token) {
      const apiUrl = `/api/v1/student-classes?branch_id=${props.branchId}`;
      const { data: allData } = await fetchAllPages(apiUrl, token, { perPage: 200, fetcher: pageLifetime.guardFetch() });
      // A validated empty page is complete. The compatibility client would just repeat this read.
      if (!pageLifetime.active) return;
      if (allData.length === 0) {
        studentCourses.value = {};
        return;
      }
      if (allData.length > 0) {
        const arr = allData;
        const map = {};
        arr.forEach((c) => {
          const sid = Number(c?.student_id ?? c?.StudentID ?? 0);
          if (!Number.isFinite(sid) || sid <= 0) return;
          if (!map[sid]) map[sid] = [];
          map[sid].push({
            id: c.id,
            student_id: sid,
            student_name: c.student_name ?? null,
            subject: c.subject,
            subject_name: c.subject_name ?? null,
            teacher_id: c.teacher_id,
            teacher_name: c.teacher_name || '',
            class_type: c.class_type,
            tutoring_billing_anomaly: c.tutoring_billing_anomaly === true,
            tutoring_billing_anomaly_reasons: c.tutoring_billing_anomaly_reasons || [],
            payment_status: c.payment_status ?? null,
            billing_verdict: c.billing_verdict ?? null,
            ScheduleMode: c.ScheduleMode ?? c.schedule_mode ?? null,
            monthly_payment: c.monthly_payment ?? null,
            rate_per_30min: c.rate_per_30min,
            current_unit_price: c.current_unit_price ?? null,
            current_unit_price_unit: c.current_unit_price_unit ?? null,
            current_unit_price_source: c.current_unit_price_source ?? null,
            agreed_renewal_price: c.agreed_renewal_price ?? null,
            duration_hours: c.duration_hours,
            payment_type: c.payment_type,
            end_date: c.end_date || (c.EndDate ? String(c.EndDate).slice(0, 10) : ''),
            sessions_purchased: c.sessions_purchased,
            remaining_sessions: c.remaining_sessions ?? c.RemainingSessions ?? null,
            sessions_used: c.sessions_used ?? c.UsedSessions ?? null,
            start_time: c.start_time,
            end_time: c.end_time,
            scheduling_policy: c.scheduling_policy,
            days_of_week: c.days_of_week,
            day_time_slots: c.day_time_slots,
            day_of_week: c.day_of_week,
            first_class_date: c.first_class_date,
            branch_id: c.branch_id,
            student_campus_id: Number(c.student?.CampusID) || null,
            branch_name: c.branch_name,
            teaching_campus_id: c.teaching_campus_id ? Number(c.teaching_campus_id) : null,
            room_name: c.room_name,
            room_id: c.room_id,
            trial_target_class_type: c.trial_target_class_type ?? null,
            settlement_day: c.settlement_day,
            monthly_sessions: c.monthly_sessions,
            memo: c.memo ?? c.Memo,
            Paid: c.Paid,
            Charge: c.Charge,
            TotalHours: c.TotalHours ?? c.total_hours ?? null,
            Rate: c.Rate ?? null,
            rate_unit: c.rate_unit ?? null,
            Pay: c.Pay,
            PackageID: c.PackageID ?? c.package_id ?? null,
            PackageName: c.PackageName ?? c.package_name ?? null,
            package_remaining_sessions: c.package_remaining_sessions ?? null,
            package_total_sessions: c.package_total_sessions ?? null,
            package_used_sessions: c.package_used_sessions ?? null,
            package_future_planned_sessions: c.package_future_planned_sessions ?? 0,
            package_overage_sessions: c.package_overage_sessions ?? 0,
            package_renewal_warning: c.package_renewal_warning ?? false,
            package_renewal_message: c.package_renewal_message ?? null,
            status: c.status ?? null,
            closed_reason: c.closed_reason ?? null,
            history_reason: c.history_reason ?? null,
            is_active_course: c.is_active_course ?? null,
            paid_at: c.paid_at ?? null,
            last_paid_at: c.last_paid_at ?? null,
            data_source: 'laravel'
          });
        });
        studentCourses.value = map;
        campusCourseMap.value = map;
        return;
      }
    }
  } catch (_) {}

  if (!pageLifetime.active) return;
  const { data } = await supabase
    .from('student-classes')
    .select('*, teacher:profiles(username)')
    .eq('branch_id', props.branchId);

  const map = {};
  (data || []).forEach(c => {
    const sid = c.student_id;
    if (!map[sid]) map[sid] = [];
    map[sid].push({ ...c, teacher_name: c.teacher?.username || '', data_source: 'supabase', _noncanonical: true });
  });
  studentCourses.value = map;
};

let searchTimer;
const debouncedLoad = () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(loadStudents, 300);
};
onUnmounted(() => {
  studentsRequestSequence++;
  clearTimeout(searchTimer);
});

// --- Expand ---
const toggleExpand = async (student, event) => {
  const scrollWrap = event?.currentTarget?.closest?.('.table-scroll-wrap');
  const scrollLeft = scrollWrap?.scrollLeft ?? 0;
  if (expandedId.value === student.id) {
    expandedId.value = null;
  } else {
    expandedId.value = student.id;
    await loadStudentCourses(student.id);
  }
  restoreTableScroll(scrollWrap, scrollLeft);
};

const focusInitialStudent = async () => {
  const targetId = Number(props.initialStudentId);
  const targetCourseId = Number(props.initialCourseId);
  const focusKey = `${targetId}:${Number.isSafeInteger(targetCourseId) && targetCourseId > 0 ? targetCourseId : ''}:${props.initialStudentIntent || ''}`;
  if (!Number.isSafeInteger(targetId) || targetId <= 0 || initialStudentFocusInFlight.value || handledInitialFocusKey.value === focusKey) return;
  const student = students.value.find((candidate) => Number(candidate?._laravelId ?? candidate?.id ?? 0) === targetId);
  if (!student) return;

  initialStudentFocusInFlight.value = true;
  try {
    if (expandedId.value !== student.id) {
      expandedId.value = student.id;
      await loadStudentCourses(student.id);
    }
    await nextTick();
    const row = typeof document !== 'undefined'
      ? document.querySelector(`[data-student-id="${student.id}"]`)
      : null;
    row?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
    const targetCourse = Number.isSafeInteger(targetCourseId) && targetCourseId > 0
      ? (studentCourses.value[student.id] || []).find((course) => Number(course?.id) === targetCourseId)
      : null;
    if (targetCourse) {
      selectStudentCourse(student.id, targetCourse.id);
      if (props.initialStudentIntent === 'edit') editCourse(targetCourse);
      else if ((props.initialStudentIntent === 'purchase' || props.initialStudentIntent === 'renew')
        && getRenewableMonthlyCourses(student.id).some((c) => c.id === targetCourse.id)) openBatchRenew(student);
      else if (props.initialStudentIntent === 'purchase' || props.initialStudentIntent === 'renew') openAddSessionsForCourse(targetCourse);
      else if (props.initialStudentIntent === 'close') closeCourseNoRenew(targetCourse, student.name);
    }
    handledInitialFocusKey.value = focusKey;
    emit('clear-initial-student');
  } finally {
    initialStudentFocusInFlight.value = false;
  }
};

// --- Student CRUD ---
const ownsStudentForm = form => pageLifetime.active && showStudentModal.value && studentForm.value === form;
const resetStudentEditor = () => {
  studentSaveError.value = '';
  studentSaving.value = false;
  pairingStudent.value = null;
  canIssuePairingCode.value = false;
  lineBindingsLoading.value = false;
  guardiansLoading.value = false;
  guardianForm.value = emptyGuardianForm();
  siblings.value = null;
};
const openAddStudent = () => {
  resetStudentEditor();
  editingStudentId.value = null;
  studentForm.value = { name: '', grade: 'J1', phone: '', school: '', parent_name: '', parent_phone: '', status: 'active', notes: '', latest_payment_note: '', rfid: '' };
  showStudentModal.value = true;
  refreshSchoolAuthToken();
};

const editStudent = (student) => {
  resetStudentEditor();
  editingStudentId.value = student.id;
  studentForm.value = {
    name: student.name,
    grade: student.grade,
    phone: student.phone || '',
    school: student.school || '',
    parent_name: student.parent_name || '',
    parent_phone: student.parent_phone || '',
    status: student.status || 'active',
    notes: student.notes || '',
    latest_payment_note: student.latest_payment_note || '',
    rfid: student.rfid || ''
  };
  showStudentModal.value = true;
  refreshSchoolAuthToken();
  const laravelId = student._laravelId ?? student.id;
  if (laravelId) {
    fetchLineBindings(laravelId);
    fetchGuardians(laravelId);
    loadSiblings(laravelId);
  }
};

const loadSiblings = async (studentId) => {
  const form = studentForm.value;
  const headers = sessionAuthHeaders();
  if (!headers || !props.branchId) return;
  try {
    const rows = await fetchSiblings(props.branchId, studentId, trackedFetch, headers);
    if (ownsStudentForm(form)) siblings.value = rows;
  } catch { /* stays hidden */ }
};

// A save already sent cannot be cancelled. Keep the form open until its result is shown,
// otherwise a saved student is missing from the list and gets created twice.
const dismissStudentModal = () => {
  if (!studentSaving.value) closeStudentModal();
};

const closeStudentModal = () => {
  showStudentModal.value = false;
  editingStudentId.value = null;
  lineBindings.value = [];
  guardians.value = [];
  guardianError.value = '';
  multiGuardianEnabled.value = null;
};

// Only the single record actually on screen. Never infer a student from names, filters or bulk selections.
onUnmounted(registerPageDiagnostics('students', () => {
  if (!pageLifetime.active || !studentsPageActive.value || !studentsLoaded.value || studentsLoading.value || studentsLoadError.value
    || showIdentityModal.value || showSchoolMerge.value || showGradePromotion.value || campusRenewOpen.value
    || showCourseModal.value || ledgerOpen.value || showDuplicateInterceptModal.value || showSessionsModal.value
    || showRenewMonthlyModal.value || batchRenewStudent.value || pairingStudent.value
    || (timelineStudent.value && studentEditorOpen.value)) return null;
  const id = timelineStudent.value ? timelineStudent.value.id
    : studentEditorOpen.value ? editingStudentId.value : expandedId.value;
  if (typeof id !== 'string' && typeof id !== 'number') return null;
  const studentId = Number(id);
  if (!Number.isSafeInteger(studentId) || studentId <= 0 || String(studentId) !== String(id)) return null;
  const matches = displayStudents.value.filter(s => Number(s.id) === studentId);
  if (matches.length !== 1 || matches[0].id !== id || !hasStudentBranch.value
    || Number(matches[0].branch_id) !== Number(props.branchId)) return null;
  return { studentId };
}));

// The editor is portalled. Hide it during KeepAlive deactivation, preserving the draft.
onDeactivated(() => { pairingStudent.value = null; studentsPageActive.value = false; showSessionsModal.value = false; });
let studentsActivatedOnce = false;
onActivated(() => {
  studentsPageActive.value = true;
  if (studentsActivatedOnce) {
    void loadStudents({ quiet: true }); // stale-while-revalidate, list stays on screen
    void loadPartnerCampuses();
  }
  studentsActivatedOnce = true;
});

const fetchLineBindings = async (studentId) => {
  const form = studentForm.value;
  if (!studentId || !ownsStudentForm(form)) return;
  lineBindingsLoading.value = true;
  lineBindings.value = [];
  canIssuePairingCode.value = false;
  try {
    const sess = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
    const token = sess?.access_token;
    if (!token) return;
    const res = await authedFetch(`/api/v1/students/${studentId}/line-bindings`, {
      headers: {}
    }, token);
    if (res.ok) {
      const json = await res.json();
      if (!ownsStudentForm(form)) return;
      lineBindings.value = json.bindings || [];
      canIssuePairingCode.value = json.can_issue_pairing_code === true; // key present only where the campus flag is on
    }
  } catch (_) { /* leave the list empty */ } finally {
    if (ownsStudentForm(form)) lineBindingsLoading.value = false;
  }
};

const sessionAuthHeaders = () => {
  const sess = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
  const token = sess?.access_token;
  if (!token) return null;
  return {
    Authorization: `Bearer ${token}`,
    Accept: 'application/json',
    'Content-Type': 'application/json',
  };
};

const fetchGuardians = async (studentId, { prefill = true } = {}) => {
  const form = studentForm.value;
  if (!studentId || !ownsStudentForm(form)) return;
  guardiansLoading.value = true;
  guardians.value = [];
  guardianError.value = '';
  multiGuardianEnabled.value = null;
  try {
    const headers = sessionAuthHeaders();
    if (!headers) return;
    const res = await trackedFetch(`/api/v1/students/${studentId}/guardians`, { headers });
    if (!ownsStudentForm(form)) return;
    // Only a confirmed flag-off response permits writing the legacy parent fields.
    if (res.status === 404) multiGuardianEnabled.value = false;
    if (!res.ok) return;
    const json = await res.json();
    if (!ownsStudentForm(form)) return;
    multiGuardianEnabled.value = true;
    guardians.value = json.guardians || [];
    // Prefill add form from legacy parent_* when no guardians yet (compat import path).
    if (prefill && !hasContactGuardian.value && (studentForm.value.parent_name || studentForm.value.parent_phone)) {
      guardianForm.value = {
        display_name: studentForm.value.parent_name || '',
        phone: studentForm.value.parent_phone || '',
        role: 'guardian',
        is_primary: true,
      };
    }
  } catch {
    if (ownsStudentForm(form)) multiGuardianEnabled.value = null;
  } finally {
    if (ownsStudentForm(form)) {
      guardiansLoading.value = false;
      if (multiGuardianEnabled.value === null) guardianError.value = '家長資料未載入，本次只儲存學生資料。';
    }
  }
};

const addGuardian = async () => {
  const form = studentForm.value;
  if (!ownsStudentForm(form)) return;
  const studentId = editingStudentId.value;
  const st = students.value.find(s => s.id === studentId);
  const laravelId = st?._laravelId ?? st?.id;
  if (!laravelId) return;
  guardianError.value = '';
  try {
    const headers = sessionAuthHeaders();
    if (!headers) return;
    const res = await trackedFetch(`/api/v1/students/${laravelId}/guardians`, {
      method: 'POST',
      headers,
      body: JSON.stringify({
        display_name: guardianForm.value.display_name || null,
        phone: guardianForm.value.phone || null,
        role: guardianForm.value.role,
        is_primary: !!guardianForm.value.is_primary,
      }),
    });
    const json = await res.json().catch(() => ({}));
    if (!ownsStudentForm(form)) return;
    if (!res.ok) {
      guardianError.value = json.message || '新增監護人失敗';
      return;
    }
    guardianForm.value = emptyGuardianForm();
    await fetchGuardians(laravelId);
  } catch (e) {
    if (ownsStudentForm(form)) guardianError.value = e?.message || '新增監護人失敗';
  }
};

const removeGuardian = async (guardianLinkId) => {
  const form = studentForm.value;
  if (!ownsStudentForm(form)) return;
  if (!confirm('確定要解除此監護人關係？')) return;
  const studentId = editingStudentId.value;
  const st = students.value.find(s => s.id === studentId);
  const laravelId = st?._laravelId ?? st?.id;
  if (!laravelId) return;
  try {
    const headers = sessionAuthHeaders();
    if (!headers) return;
    const res = await trackedFetch(`/api/v1/students/${laravelId}/guardians/${guardianLinkId}`, {
      method: 'DELETE',
      headers,
    });
    if (res.ok && ownsStudentForm(form)) {
      await fetchGuardians(laravelId);
    }
  } catch {
    /* ignore network errors; list refresh will surface state */
  }
};

const toastMsg = ref('');
const toastVisible = ref(false);
let toastTimer = null;
const showToast = (msg) => {
  toastMsg.value = msg;
  toastVisible.value = true;
  if (toastTimer) clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { toastVisible.value = false; }, 2500);
};

const identityAuthHeaders = () => {
  const sess = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
  return {
    'Content-Type': 'application/json',
    'Authorization': `Bearer ${sess?.access_token || ''}`,
  };
};

const loadIdentityData = async () => {
  identityLoading.value = true;
  identityError.value = '';
  try {
    const query = identityQuery.value.trim();
    const res = await trackedFetch(`/api/v1/student-identities${query ? `?q=${encodeURIComponent(query)}` : ''}`, {
      headers: identityAuthHeaders(),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data?.message || '無法載入身份資料');
    identityStudents.value = data.students || [];
    identityGroups.value = data.groups || [];
  } catch (e) {
    identityError.value = e?.message || '無法載入身份資料';
  } finally {
    identityLoading.value = false;
  }
};

const openIdentityModal = async () => {
  showIdentityModal.value = true;
  selectedIdentityStudentIds.value = [];
  identityAudit.value = [];
  await loadIdentityData();
};

const closeIdentityModal = () => {
  showIdentityModal.value = false;
  selectedIdentityStudentIds.value = [];
  identityAudit.value = [];
};

const searchIdentityStudents = () => loadIdentityData();

const toggleIdentityCandidate = (studentId) => {
  const ids = selectedIdentityStudentIds.value;
  if (ids.includes(studentId)) {
    selectedIdentityStudentIds.value = ids.filter((id) => id !== studentId);
  } else if (ids.length < 2) {
    selectedIdentityStudentIds.value = [...ids, studentId];
  }
};

const linkIdentityStudents = async () => {
  if (selectedIdentityStudentIds.value.length !== 2 || identitySaving.value) return;
  identitySaving.value = true;
  identityError.value = '';
  try {
    const res = await trackedFetch('/api/v1/student-identities/link', {
      method: 'POST',
      headers: identityAuthHeaders(),
      body: JSON.stringify({
        first_student_id: selectedIdentityStudentIds.value[0],
        second_student_id: selectedIdentityStudentIds.value[1],
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data?.message || Object.values(data?.errors || {}).flat().join('、') || '建立身份關聯失敗');
    selectedIdentityStudentIds.value = [];
    showToast('身份關聯已建立，預設為關閉狀態');
    await loadIdentityData();
  } catch (e) {
    identityError.value = e?.message || '建立身份關聯失敗';
  } finally {
    identitySaving.value = false;
  }
};

const updateIdentityMode = async (group, mode) => {
  group.mode = mode;
  identityError.value = '';
  try {
    const res = await trackedFetch(`/api/v1/student-identities/${group.id}/access`, {
      method: 'PUT',
      headers: identityAuthHeaders(),
      body: JSON.stringify({ mode: group.mode }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data?.message || '更新試點狀態失敗');
    showToast(`群組狀態已更新為 ${group.mode}`);
  } catch (e) {
    identityError.value = e?.message || '更新試點狀態失敗';
    await loadIdentityData();
  }
};

const loadIdentityAudit = async (groupId) => {
  try {
    const res = await trackedFetch(`/api/v1/student-identities/${groupId}/audit`, { headers: identityAuthHeaders() });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data?.message || '無法載入稽核紀錄');
    identityAudit.value = data.audit || [];
  } catch (e) {
    identityError.value = e?.message || '無法載入稽核紀錄';
  }
};

const deleteSelectedStudents = async () => {
  const ids = selectedStudentIds.value.map(v => Number(v)).filter(v => Number.isFinite(v) && v > 0);
  if (ids.length === 0) {
    alert('請先勾選要刪除的學生');
    return;
  }

  if (!confirm(`確定要批量刪除 ${ids.length} 位學生嗎？\n\n系統會一併刪除相關課程、排課、評量與帳務資料。已有帳務紀錄（帳單、收款、繳費回報）的學生不能刪除，請改用停用。`)) return;

  try {
    const token = await getAccessToken();
    if (!token) {
      alert('請重新登入後再試');
      return;
    }

    const res = await authedFetch('/api/v1/students/bulk-delete', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      },
      body: JSON.stringify({ student_ids: ids })
    }, token);

    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      const invalidIds = Array.isArray(json?.invalid_ids) ? json.invalid_ids : [];
      const detail = invalidIds.length > 0 ? `\n無法刪除 ID：${invalidIds.join(', ')}` : '';
      alert((json?.message || '批量刪除失敗') + detail);
      return;
    }

    expandedId.value = null;
    clearSelectedStudents();
    await loadStudents();
    await loadAllStudentCourses();
    alert(json?.message || `已批量刪除 ${ids.length} 位學生`);
  } catch (e) {
    alert('批量刪除失敗：' + (e?.message || '請稍後再試'));
  }
};

const deleteStudent = async (student) => {
  const name = student?.name || '此學生';
  if (!confirm(`確定要刪除「${name}」嗎？\n\n系統會一併刪除該學生相關課程、排課、評量與帳務資料。已有帳務紀錄（帳單、收款、繳費回報）的學生不能刪除，請改用停用。`)) return;

  const laravelId = student?._laravelId ?? student?.id;
  if (!laravelId) {
    alert('刪除失敗：找不到學生 ID');
    return;
  }

  try {
    const token = await getAccessToken();
    if (!token) {
      alert('請重新登入後再試');
      return;
    }

    const res = await authedFetch(`/api/v1/students/${laravelId}`, {
      method: 'DELETE',
      headers: {
        'Accept': 'application/json'
      }
    }, token);

    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      const msg = json?.message || '刪除失敗';
      alert(msg);
      return;
    }

    if (expandedId.value === student.id) {
      expandedId.value = null;
    }
    selectedStudentIds.value = selectedStudentIds.value.filter(id => id !== Number(laravelId));
    await loadStudents();
    await loadAllStudentCourses();
    alert(`已刪除 ${name}`);
  } catch (e) {
    alert('刪除失敗：' + (e?.message || '請稍後再試'));
  }
};

const bindRfidFromTemp = async () => {
  const form = studentForm.value;
  if (studentSaving.value || form.cardBusy || form.cardUnknown || !ownsStudentForm(form)) return;
  if (!props.branchId) { alert('請先選擇分校'); return; }
  form.cardBusy = true;
  try {
    const token = await getAccessToken();
    if (!ownsStudentForm(form)) return;
    if (!token) { alert('請重新登入'); return; }
    const res = await authedFetch(`/api/v1/temp-rfid?campus_id=${props.branchId}`, {
      headers: {}
    }, token);
    const json = await res.json().catch(() => ({}));
    if (!ownsStudentForm(form)) return;
    if (!res.ok) {
      alert(`取得暫存 RFID 失敗（HTTP ${res.status}）${json?.message ? '：' + json.message : ''}`);
      return;
    }
    if (json?.data?.rfid) {
      form.pendingCard = json.data.rfid;
    } else {
      alert('暫無刷卡資料，請先刷卡後 5 分鐘內點擊綁定');
    }
  } catch (e) {
    if (ownsStudentForm(form)) alert('取得暫存 RFID 失敗');
  } finally {
    form.cardBusy = false;
  }
};

// in-app #381: release the card immediately (server-side; the campus gate applies).
const unbindStudentRfid = async () => {
  const form = studentForm.value;
  if (!form.rfid || form.pendingCard) return;
  if (studentSaving.value || form.cardBusy || form.cardUnknown || !ownsStudentForm(form)) return;
  const st = students.value.find(s => s.id === editingStudentId.value);
  // Both loaders normalize the API row. Refuse to unbind if the server and list IDs disagree.
  const laravelId = st && st._laravelId && Number(st._laravelId) === Number(st.id) ? st._laravelId : null;
  if (!laravelId) { alert('目前無法確認學生的系統編號，請重新整理後再試。'); return; }
  if (!confirm('確定要解除這張卡片的綁定嗎？解除後學生刷這張卡不會再記錄到課，卡片可以再綁給別人。')) return;
  form.cardBusy = true;
  try {
    const token = await getAccessToken();
    if (!ownsStudentForm(form)) return;
    if (!token) { alert('請重新登入'); return; }
    const res = await authedFetch(`/api/v1/students/${laravelId}/bind-card`, { method: 'DELETE' }, token);
    const json = await res.json().catch(() => ({}));
    if (!ownsStudentForm(form)) return;
    if (!res.ok) {
      alert(`解除綁定失敗（HTTP ${res.status}）${json?.message ? '：' + json.message : ''}`);
      return;
    }
    form.rfid = '';
    form.pendingCard = '';
    // No second "mirror" write: `supabase` here is the same Laravel API, and the DELETE above already cleared the card (#3758).
    loadStudents();
  } catch (e) {
    if (ownsStudentForm(form)) alert('解除綁定失敗');
  } finally {
    form.cardBusy = false;
  }
};

const submitStudent = async () => {
  if (!studentEditorOpen.value || studentSaving.value || studentForm.value.cardBusy || !pageLifetime.active) return;
  const trimmedName = (studentForm.value.name || '').trim();
  if (!trimmedName) { alert('姓名不得為空'); return; }
  studentForm.value.name = trimmedName;
  if (!editingStudentId.value && !props.branchId) {
    alert('請先在上方「切換分校」選擇要新增學生的分校');
    return;
  }
  const payload = {
    name: trimmedName,
    grade: studentForm.value.grade,
    phone: studentForm.value.phone,
    school: studentForm.value.school,
    notes: studentForm.value.notes
  };
  // Guardians SSOT when multi-guardian edit UI is active: do not POST stale parent_* fields.
  if (showLegacyParentFields.value) {
    payload.parent_name = studentForm.value.parent_name;
    payload.parent_phone = studentForm.value.parent_phone;
  }
  const form = studentForm.value;
  // A normal edit must not rebind a card that may have been released in another tab.
  const card = form.pendingCard;
  const originalId = editingStudentId.value;
  const owns = () => ownsStudentForm(form) && editingStudentId.value === originalId;
  studentSaveError.value = '';
  studentSaving.value = true;
  try {
    const token = await getAccessToken();
    if (!owns()) return;
    if (!token) {
      studentSaveError.value = '登入已過期，請重新登入後再儲存。';
      return;
    }
    if (originalId) {
      payload.status = form.status;
      const st = students.value.find(s => s.id === originalId);
      const id = st?._laravelId ?? originalId;
      // supabase.from('students').update() is an adapter for this same PUT.
      // Neither an acknowledgement nor a lost response should submit it again.
      const res = await authedFetch(`/api/v1/students/${id}`, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(payload),
      }, token);
      if (!owns()) return;
      if (!res.ok) {
        const body = await res.json().catch(() => ({}));
        if (owns()) studentSaveError.value = humanizeApiErrorMessage(body.message || '未能確認儲存結果，請先核對學生資料。');
        return;
      }
      if (card) {
        const bound = await authedFetch(`/api/v1/students/${id}/bind-card`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ rfid: card }),
        }, token).catch(() => null);
        if (!owns()) return;
        if (!bound?.ok) {
          // The PUT is final. A rejected or interrupted card change must not
          // look bound or get resubmitted as part of the next ordinary edit.
          form.pendingCard = '';
          const problem = bound ? await bound.json().catch(() => ({})) : {};
          if (!owns()) return;
          form.cardUnknown = !bound || bound.status >= 500;
          studentSaveError.value = form.cardUnknown
            ? '學生資料已儲存，卡片綁定結果尚未確認。'
            : problem?.error === 'rfid_already_bound'
              ? '學生資料已儲存。這張卡片已綁定同校其他學生，請換卡再刷。'
              : '學生資料已儲存，卡片綁定失敗。請確認後重新刷卡。';
          void loadStudents();
          return;
        }
      }
    } else {
      const body = {
        branch_id: Number(props.branchId),
        name: payload.name,
        grade: payload.grade,
        phone: payload.phone || '',
        school: payload.school || '',
        parent_name: payload.parent_name || '',
        parent_phone: payload.parent_phone || '',
        notes: payload.notes || '',
        status: 'active'
      };
      if (card) body.rfid = card;
      const res = await authedFetch('/api/v1/students', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(body)
      }, token);
      if (!owns()) return;
      if (!res.ok) {
        const err = await res.json().catch(() => ({}));
        const details = err?.errors ? Object.values(err.errors || {}).flat().join(' ') : '';
        const generic = String(err?.message || '').trim();
        const msg = (details && (!generic || generic === 'The given data was invalid.' || generic === 'The given data was invalid'))
          ? details
          : (generic || details || '新增學生失敗，請稍後再試');
        if (owns()) studentSaveError.value = humanizeApiErrorMessage(msg);
        return;
      }
    }
    closeStudentModal();
    loadStudents();
    loadAllStudentCourses();
  } catch {
    if (owns()) studentSaveError.value = '連線中斷，還沒確認是否儲存。請先核對學生資料，避免重複送出。';
  } finally {
    if (studentForm.value === form) studentSaving.value = false;
  }
};

// --- Course CRUD ---
const loadRoomsForBranch = async () => {
  if (!pageLifetime.active) return;
  if (!props.branchId) { rooms.value = []; return; }
  try {
    const token = await getAccessToken();
    if (!pageLifetime.active) return;
    const headers = { 'Accept': 'application/json' };
    if (token) headers['Authorization'] = `Bearer ${token}`;
    const res = await trackedFetch(`/api/v1/rooms?branch_id=${props.branchId}&shared=1`, { credentials: 'include', headers });
    if (res.ok) {
      const data = await res.json();
      rooms.value = Array.isArray(data) ? data : [];
    } else {
      rooms.value = [];
    }
  } catch {
    rooms.value = [];
  }
};

const beginAddCourse = useScopedConfirm(() => [props.branchId, props.userRole]);
const openAddCourse = async (student) => {
  const review = beginAddCourse();
  const sid = Number(student?._laravelId ?? student?.id ?? 0);
  if (sid > 0) {
    try {
      const token = await getAccessToken();
      if (!review.owns() || !pageLifetime.active) return;
      if (token) {
        // in-app #427: the server's 進行中 verdict, every campus (same as the create-time guard).
        const res = await authedFetch(`/api/v1/students/${sid}/active-courses`, {
          headers: { 'Accept': 'application/json' },
        }, token);
        if (res.ok) {
          const json = await res.json();
          if (!review.owns() || !pageLifetime.active) return;
          const active = json?.courses || [];
          if (json?.precheck_scope === 'teacher_courses' && !await review.ask({
            title: '請先確認是否重複建課',
            message: '此預檢只列出你可見的課程，無法排除其他老師的課程重複。請先向主任確認；送出時仍會檢查，這不是強制建立。',
            confirmLabel: '繼續填寫',
          })) return;
          if (active.length > 0) {
            duplicateConflicts.value = normalizeActiveCourseConflicts(active);
            interceptPendingStudent.value = student;
            showDuplicateInterceptModal.value = true;
            return;
          }
        }
      }
    } catch { /* proceed normally if check fails */ }
  }
  if (review.owns() && pageLifetime.active) proceedOpenAddCourse(student);
};

const proceedOpenAddCourse = (student) => {
  if (!pageLifetime.active || courseEditSaving.value) return;
  showDuplicateInterceptModal.value = false;
  selectedStudent.value = student;
  editingCourseId.value = null;
  editingCourseFromLaravel.value = false;
  const today = ymdInTaipei();
  courseForm.value = {
    subject: 'Math', teacher_id: '', class_type: 'one_on_one',
    rate_per_30min: 500, duration_hours: 2, payment_type: 'session',
    sessions_purchased: 8, settlement_day: null, monthly_sessions: null,
    day_of_week: 0, days_of_week: [], day_time_slots: [], start_time: '16:00', end_time: '18:00',
    first_class_date: today, teaching_campus_id: null, original_teaching_campus_id: null, room_id: null, memo: ''
  };
  loadRoomsForBranch();
  void loadPartnerCampuses();
  showCourseModal.value = true;
};

async function onEnrollmentConflictDecision(decision) {
  const payload = interceptOriginalPayload.value;
  if (!payload) {
    showDuplicateInterceptModal.value = false;
    if (interceptPendingStudent.value) {
      proceedOpenAddCourse(interceptPendingStudent.value);
    }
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
    if (payload.scheduling_policy === 'manual_occurrence' && result?.student_class_id) {
      openManualSessionInCourseMgmt(result.student_id ?? payload.student_id, result.student_class_id);
      return;
    }
    await loadStudents();
  } catch (err) {
    alert(err?.message || '建立失敗，請稍後再試');
  } finally {
    forceSubmitting.value = false;
  }
}

const interceptGoToPurchase = (conflict) => {
  showDuplicateInterceptModal.value = false;
  const student = interceptPendingStudent.value;
  if (!student) {
    alert('找不到這位學生，請重新整理後再試。');
    return;
  }
  const target = findCourseForPurchase(
    collectStudentCourses(studentCourses.value, student),
    conflict,
  );
  if (target) {
    openAddSessionsForCourse(target);
    return;
  }
  alert('找不到要續課的課程，請重新整理後再從課程列點「續課」。');
};

const editCourse = (course) => {
  if (courseEditSaving.value) return;
  courseEditError.value = '';
  courseEditConflicts.value = [];
  selectedStudent.value = students.value.find((s) => Number(s?.id) === Number(course?.student_id) || Number(s?._laravelId) === Number(course?.student_id));
  editingCourseId.value = course.id;
  editingCourseRaw.value = course;
  editingCourseFromLaravel.value = isLaravelCourse(course);
  courseForm.value = {
    student_id: getLaravelStudentId(selectedStudent.value) ?? course.student_id ?? course.StudentID ?? '',
    subject: course.subject,
    teacher_id: course.teacher_id || '',
    class_type: course.class_type,
    trial_target_class_type: course.trial_target_class_type ?? null,
    rate_per_30min: course.rate_per_30min,
    duration_hours: course.duration_hours,
    payment_type: course.payment_type || 'session',
    sessions_purchased: course.sessions_purchased || 8,
    settlement_day: course.settlement_day ?? null,
    monthly_sessions: course.monthly_sessions ?? null,
    day_of_week: course.day_of_week || 0,
    rate_unit: course.rate_unit || 'session',
    ...(() => {
      const dowBase = Array.isArray(course.days_of_week)
        ? course.days_of_week.map(Number).filter((d) => d >= 1 && d <= 7)
        : (course.day_of_week ? [Number(course.day_of_week)] : []);
      const mappedSlots = Array.isArray(course.day_time_slots) && course.day_time_slots.length
        ? course.day_time_slots.map((slot) => ({
          day: Number(slot?.day || 0),
          start_time: normalizeTo30Min(slot?.start_time || course.start_time || '16:00'),
          duration_hours: Number(slot?.duration_hours || 0) || course.duration_hours || 2,
        })).filter((slot) => slot.day >= 1 && slot.day <= 7)
        : (dowBase.length
          ? dowBase.map((day) => ({
            day: Number(day),
            start_time: normalizeTo30Min(course.start_time || '16:00'),
            duration_hours: course.duration_hours || 2,
          }))
          : []);
      const slotDays = mappedSlots.map((s) => s.day).filter((d) => d >= 1 && d <= 7);
      // 有時段時以 day_time_slots 為準（與列表 scheduleDisplayLines 一致），勿與 API days_of_week 聯集以免多出幽靈星期
      const days_of_week = mappedSlots.length > 0
        ? [...new Set(slotDays)].sort((a, b) => a - b)
        : [...new Set(dowBase)].sort((a, b) => a - b);
      return { days_of_week, day_time_slots: mappedSlots };
    })(),
    start_time: normalizeTo30Min(course.start_time || '16:00'),
    end_time: course.end_time || '18:00',
    first_class_date: course.first_class_date || '',
    teaching_campus_id: course.teaching_campus_id ? Number(course.teaching_campus_id) : null,
    original_teaching_campus_id: course.teaching_campus_id ? Number(course.teaching_campus_id) : null,
    room_id: course.room_id ?? null,
    memo: course.memo || '',
    paid_at: course.paid_at || course.last_paid_at || '',
    original_paid_at: course.paid_at || course.last_paid_at || ''
  };
  courseFormSnapshot.value = JSON.stringify(courseForm.value);
  loadRoomsForBranch();
  void loadPartnerCampuses();
  showCourseModal.value = true;
};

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
    renewal_warning: c.package_renewal_warning ?? false,
    renewal_message: c.package_renewal_message ?? null,
  };
});
const editContextTitle = computed(() => {
  const c = editingCourseRaw.value;
  if (!c) return '';
  const subjectLabel = c.subject_name || c.subject || '';
  const studentName = selectedStudent.value?.name || c.student_name || '';
  return studentName ? `正在編輯：${subjectLabel} ／ ${studentName}` : `正在編輯：${subjectLabel}`;
});

const resetCourseModal = () => {
  showCourseModal.value = false;
  editingCourseId.value = null;
  editingCourseRaw.value = null;
  editingCourseFromLaravel.value = false;
  courseEditError.value = '';
  courseEditNeedsAdjustment.value = false;
};

const closeCourseModal = () => {
  if (courseEditSaving.value) return false;
  if (courseFormDirty.value && !window.confirm('課程設定還沒儲存，要放棄修改嗎？')) return false;
  resetCourseModal();
  return true;
};

const guardCourseDismissal = (event) => {
  if (courseEditSaving.value) event.preventDefault();
};

const openLessonAdjustment = () => {
  const course = editingCourseRaw.value;
  const name = selectedStudent.value?.name || '';
  if (!course || !closeCourseModal()) return;
  emit('navigate', { ...buildCourseMgmtOpsNav(course, { intent: 'lessons' }), studentName: name });
};

const handleOpenBillingFromEdit = () => {
  if (courseEditSaving.value) return;
  const course = editingCourseRaw.value;
  if (!course) return;
  if (!closeCourseModal()) return;
  goToTuitionBilling(course);
};

// in-app #382: a manual course has no lesson yet; schedule the first one in course management.
const openManualSessionInCourseMgmt = (studentId, courseId) => emit('navigate', buildManualSessionNav(studentId, courseId));

const handleUniversalSchedulerSuccess = async (result) => {
  if (result?.scheduling_policy === 'manual_occurrence' && result.student_class_id) {
    closeCourseModal();
    openManualSessionInCourseMgmt(result.student_id, result.student_class_id);
    return;
  }
  const sid = selectedStudent.value?.id;
  closeCourseModal();
  if (sid != null) {
    await loadStudentCourses(sid);
  }
  await loadAllStudentCourses();
};

const handleSchedulerDuplicate = (evt) => {
  closeCourseModal();
  duplicateConflicts.value = normalizeDuplicateConflicts(evt?.conflicts);
  interceptPendingStudent.value = selectedStudent.value;
  interceptOriginalPayload.value = evt?.originalPayload || null;
  interceptPendingClassType.value = String(evt?.originalPayload?.class_type || '');
  showDuplicateInterceptModal.value = true;
};

const parseApiErrorMessage = (err, fallback = '操作失敗') => {
  const firstConflict = Array.isArray(err?.conflicts) ? err.conflicts[0] : null;
  const serverMessage = String(err?.message || firstConflict?.message || '').trim();
  const actions = Array.isArray(err?.suggested_actions)
    ? err.suggested_actions
    : (Array.isArray(firstConflict?.suggested_actions) ? firstConflict.suggested_actions : []);
  const actionLine = actions.length
    ? `\n下一步：${actions.slice(0, 3).join('；')}`
    : '';

  // Prefer the server message when it already names occupants (in-app #310).
  if (serverMessage && (serverMessage.includes('此時段已有') || serverMessage.includes('overlap') || firstConflict?.overlap_summary)) {
    return `${serverMessage}${actionLine}`;
  }

  if (firstConflict?.type === 'teacher_capacity') {
    const summary = String(firstConflict.overlap_summary || '').trim();
    const current = Number(firstConflict.current_students ?? 0);
    const allowed = Number(firstConflict.allowed_students ?? 0);
    const start = String(firstConflict.start_time || '');
    const end = String(firstConflict.end_time || '');
    const timeLabel = start && end ? `（${start}~${end}）` : '';
    const who = summary ? ` 此時段已有：${summary}。` : '';
    return `老師在此時段${timeLabel}已達可排學生上限（目前 ${current} 位／上限 ${allowed} 位），請改時段、老師或課型。${who}${actionLine}`;
  }
  if (firstConflict?.type === 'room_capacity') {
    const summary = String(firstConflict.overlap_summary || '').trim();
    const roomName = firstConflict.room_name || `#${firstConflict.room_id || ''}`;
    const current = Number(firstConflict.current_students ?? 0);
    const allowed = Number(firstConflict.allowed_students ?? 0);
    const start = String(firstConflict.start_time || '');
    const end = String(firstConflict.end_time || '');
    const timeLabel = start && end ? `（${start}~${end}）` : '';
    const who = summary ? ` 此時段已有：${summary}。` : '';
    return `教室「${roomName}」在此時段${timeLabel}已滿（可容納學生 ${allowed} 位、目前 ${current} 位），請換教室或時段。${who}${actionLine}`;
  }

  const details = err?.errors ? Object.values(err.errors || {}).flat().join(' ') : '';
  const generic = serverMessage;
  if (details && (!generic || generic === 'The given data was invalid.' || generic === 'The given data was invalid')) {
    return details;
  }
  return (generic || details || fallback) + actionLine;
};

const courseScheduleFingerprint = (form) => {
  const slots = (form?.day_time_slots || []).map((slot) => [
    Number(slot?.day || 0),
    normalizeTo30Min(slot?.start_time || form?.start_time || '16:00'),
    Number(slot?.duration_hours || form?.duration_hours || 2),
  ]).sort((a, b) => a[0] - b[0] || a[1].localeCompare(b[1]));
  return JSON.stringify({
    slots,
    days: [...new Set((form?.days_of_week || []).map(Number))].sort((a, b) => a - b),
    duration: Number(form?.duration_hours || 2),
    start: normalizeTo30Min(form?.start_time || '16:00'),
    first: String(form?.first_class_date || '').slice(0, 10),
  });
};

const persistCourse = async () => {
  const form = courseForm.value;
  const student = selectedStudent.value;
  if (!student) {
    courseEditError.value = '找不到課程所屬學生。請關閉此視窗，再從學生清單開啟課程。';
    return;
  }
  const courseId = editingCourseId.value;
  const rawCourse = editingCourseRaw.value;
  const originalSnapshot = courseFormSnapshot.value;
  const laravelStudentId = student._laravelId ?? student.id;

  if (!courseId) {
    if (!form.first_class_date) {
      alert('請選擇開課日');
      return;
    }
    if (form.payment_type === 'monthly' && (form.settlement_day == null || form.settlement_day < 1 || form.settlement_day > 31)) {
      alert('月結制度請選擇結算日（每月 1–31 號）');
      return;
    }
    if (!form.days_of_week || form.days_of_week.length === 0) {
      alert('請至少新增一個上課時段');
      return;
    }
    if (!form.teacher_id) {
      alert('請選擇老師');
      return;
    }
    try {
      const token = await getAccessToken();
      if (!token) {
        alert('請重新登入後再試');
        return;
      }
      const body = {
        student_id: laravelStudentId,
        subject: form.subject,
        teacher_id: form.teacher_id,
        class_type: form.class_type,
        rate_per_30min: form.rate_per_30min,
        rate_unit: form.rate_unit || 'session',
        duration_hours: form.duration_hours,
        payment_type: form.payment_type,
        sessions_purchased: form.payment_type === 'session' ? (form.sessions_purchased || 8) : 0,
        first_class_date: form.first_class_date,
        days_of_week: form.days_of_week,
        start_time: form.start_time,
        day_time_slots: (form.day_time_slots || [])
          .map((slot) => ({
            day: Number(slot?.day || 0),
            start_time: normalizeTo30Min(slot?.start_time || form.start_time || '16:00'),
            duration_minutes: Number(slot?.duration_hours || 0) > 0 ? Math.round(Number(slot.duration_hours) * 60) : undefined,
          }))
          .filter((slot) => slot.day >= 1 && slot.day <= 7),
        room_id: form.room_id || null,
        settlement_day: form.payment_type === 'monthly' ? form.settlement_day : null,
        monthly_sessions: form.payment_type === 'monthly' ? (form.monthly_sessions || null) : null,
        Memo: form.memo || null
      };
      const res = await authedFetch('/api/v1/student-classes', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(body)
      }, token);
      if (!res.ok) {
        const err = await res.json().catch(() => ({}));
        alert(parseApiErrorMessage(err, '新增課程失敗'));
        return;
      }
      const created = await res.json();
      closeCourseModal();
      await loadStudentCourses(student.id);
      await loadAllStudentCourses();
      return;
    } catch (e) {
      alert('連線失敗：' + (e?.message || '請稍後再試'));
      return;
    }
  }

  if (editingCourseFromLaravel.value) {
    try {
      const token = await getAccessToken();
      if (!token) {
        courseEditError.value = '請重新登入後再試。';
        return;
      }
      const isPackageCourse = isPackageMember(rawCourse);
      const originalForm = originalSnapshot ? JSON.parse(originalSnapshot) : null;
      const scheduleChanged = !originalForm || courseScheduleFingerprint(form) !== courseScheduleFingerprint(originalForm);
      const body = {
        subject: form.subject,
        teacher_id: form.teacher_id || null,
        class_type: form.class_type,
        rate_per_30min: form.rate_per_30min,
        rate_unit: form.rate_unit || 'session',
        payment_type: form.payment_type,
        sessions_purchased: form.sessions_purchased,
        ...(scheduleChanged ? {
          duration_hours: form.duration_hours,
          days_of_week: form.days_of_week?.length ? form.days_of_week : (form.day_of_week ? [form.day_of_week] : []),
          start_time: form.start_time,
          day_time_slots: (form.day_time_slots || [])
            .map((slot) => ({
              day: Number(slot?.day || 0),
              start_time: normalizeTo30Min(slot?.start_time || form.start_time || '16:00'),
              duration_minutes: Number(slot?.duration_hours || 0) > 0 ? Math.round(Number(slot.duration_hours) * 60) : undefined,
            }))
            .filter((slot) => slot.day >= 1 && slot.day <= 7),
          end_time: computeEndTime(form.start_time, form.duration_hours),
          first_class_date: form.first_class_date || null,
          force_rebuild_if_mismatch: true,
        } : {}),
        ...(String(form.teaching_campus_id ?? '') !== String(form.original_teaching_campus_id ?? '')
          ? { teaching_campus_id: form.teaching_campus_id || null }
          : {}),
        room_id: form.room_id || null,
        ...trialTargetPayload(form),
        settlement_day: form.payment_type === 'monthly' ? form.settlement_day : null,
        monthly_sessions: form.payment_type === 'monthly' ? form.monthly_sessions : null,
        Memo: form.memo || null
      };
      if (isPackageCourse) delete body.remaining_sessions;
      // A schedule edit must not send an unchanged payment field. An empty
      // paid_at can otherwise be interpreted as a request to undo a payment.
      if (String(form.paid_at || '') !== String(form.original_paid_at || '')) {
        body.paid_at = form.paid_at || null;
      }
      const res = await authedFetch(`/api/v1/student-classes/${courseId}`, {
        method: 'PUT',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(body)
      }, token);
      if (res.ok) {
        const payload = await res.json().catch(() => ({}));
        const sync = payload?.session_sync || {};
        let successMsg = '課程已更新。';
        if (sync?.rebuilt) {
          successMsg += ` 已重排 ${Number(sync.created_sessions || 0)} 堂。`;
          if (sync?.reason === 'start_date_changed' || sync?.reason === 'start_date_aligned') {
            successMsg += '（依開課日調整）';
          } else if (sync?.reason === 'schedule_changed') {
            successMsg += '（依固定星期/時段調整）';
          }
          if (sync?.reason === 'start_date_aligned') {
            successMsg += '（堂次首日已與開課日重新對齊）';
          }
        } else if (sync?.reason === 'future_schedule_times_synced') {
          successMsg += ` 已同步 ${Number(sync.updated_future_sessions || 0)} 堂未來課程時段。`;
        } else if (sync?.reason === 'history_exists') {
          successMsg += ' 本課已有出缺勤/核准紀錄，為保留歷史資料未重排堂次。';
          if (Number(sync?.updated_future_sessions || 0) > 0) {
            successMsg += ` 已同步 ${Number(sync.updated_future_sessions || 0)} 堂未來課程時段。`;
          }
        } else if (sync?.reason === 'start_date_unchanged') {
          successMsg += ' 開課日未變更，故未重排堂次。';
        } else if (sync?.reason === 'start_date_not_updated') {
          successMsg += ' 本次未更新開課日，故未重排堂次。';
        }
        if (payload?.scope_warning) {
          successMsg += `\n\n⚠️ 學段提示：${payload.scope_warning}`;
        }
        const savedTitle = courseSaveResultTitle(rawCourse?.Charge ?? rawCourse?.charge, payload);
        if (editingCourseId.value === courseId) resetCourseModal();
        const billToast = billBehindFeeToast(payload); // #5930 (b)
        if (billToast) {
          toastRef.value?.show?.({ ...billToast, description: [billToast.description, sync?.warning].filter(Boolean).join('\n\n') });
        } else if (sync?.warning) {
          toastRef.value?.show?.({ title: '部分堂次未同步', description: sync.warning, variant: 'warning', durationMs: 8000 });
        } else {
          toastRef.value?.show?.({ title: savedTitle, description: successMsg, variant: 'success', durationMs: 4000 });
        }
        await loadAllStudentCourses();
        await loadStudentCourses(student.id);
        return;
      }
      const err = await res.json().catch(() => ({}));
      courseEditNeedsAdjustment.value = isLockedLessonCountError(err) && !isPackageMember(rawCourse);
      courseEditConflicts.value = Array.isArray(err?.conflicts) ? err.conflicts : [];
      // The clash itself shows under its slot row; the footer only points there.
      courseEditError.value = slotSaveErrorMessage(courseEditConflicts.value, form.day_time_slots, parseApiErrorMessage(err, '更新課程失敗'));
      return;
    } catch (error) {
      // A Laravel course must never silently fall through to the legacy
      // Supabase writer after a network or parsing failure.
      courseEditError.value = error?.message || '連線失敗，請稍後再試。';
      return;
    }
  }
  const base = {
    student_id: student.id,
    branch_id: props.branchId,
    subject: form.subject,
    teacher_id: form.teacher_id || null,
    class_type: form.class_type,
    ...trialTargetPayload(form),
    rate_per_30min: form.rate_per_30min,
    duration_hours: form.duration_hours,
    payment_type: form.payment_type,
    sessions_purchased: form.sessions_purchased,
    start_time: form.start_time,
    end_time: computeEndTime(form.start_time, form.duration_hours),
    first_class_date: form.first_class_date || null
  };
  base.day_of_week = form.day_of_week;
  const { error } = await supabase
    .from('student-classes')
    .update(base)
    .eq('id', courseId);
  if (error) {
    courseEditError.value = '更新課程失敗：' + (error?.message || '請稍後再試');
    return;
  }
  if (editingCourseId.value === courseId) resetCourseModal();
  alert('課程已更新。');
  await loadAllStudentCourses();
};

// Why 儲存 is disabled: the first form error, so the button never fails without a reason.
const courseEditBlockedReason = computed(() => {
  const first = Object.values(editFormRef.value?.fieldErrors || {})[0];
  return first ? `還不能儲存：${first}` : '';
});

const submitCourse = async () => {
  if (!courseEditorOpen.value || courseEditSaving.value || partnerEditLoading.value || editFormRef.value?.hasErrors) return;
  courseEditError.value = '';
  courseEditNeedsAdjustment.value = false;
  courseEditConflicts.value = [];
  courseEditSaving.value = true;
  try {
    await persistCourse();
  } finally {
    courseEditSaving.value = false;
  }
};

const deleteCourse = async (course) => {
  if (!confirm('確定刪除此課程設定？')) return;
  const notify = (title, description, variant = 'error') => {
    toastRef.value?.show?.({ title, description, variant, durationMs: 6000 });
  };
  const refusalMessage = (error) => parseApiErrorMessage({
    ...error,
    message: humanizeApiErrorMessage(error?.message || ''),
  }, '目前無法刪除此課程，請稍後再試。');
  let deleted = false;
  try {
    if (isLaravelCourse(course)) {
      const token = await getAccessToken();
      if (!token) {
        notify('無法刪除課程', '請重新登入後再試。');
        return;
      }
      const res = await authedFetch(`/api/v1/student-classes/${course.id}`, {
        method: 'DELETE',
        credentials: 'include',
        headers: {}
      }, token);
      if (!res.ok) {
        const error = await res.json().catch(() => ({}));
        notify('無法刪除課程', res.status >= 500
          ? '目前無法刪除此課程，請稍後再試。'
          : refusalMessage(error));
        return;
      }
      deleted = true;
      const sid = selectedStudent.value?.id ?? Object.keys(studentCourses.value).find(sid => (studentCourses.value[sid] || []).some(c => c.id === course.id));
      if (sid) await loadStudentCourses(sid);
    } else {
      const { error } = await supabase.from('student-classes').delete().eq('id', course.id);
      if (error) {
        notify('無法刪除課程', refusalMessage(error));
        return;
      }
      deleted = true;
    }
    await loadAllStudentCourses();
    notify('課程已刪除', '若清單尚未更新，請重新整理確認。', 'success');
  } catch (_) {
    // A successful write followed by a failed refresh must never repeat DELETE.
    // A transport failure before a response leaves the write outcome unknown.
    if (deleted) notify('課程已刪除', '清單暫時無法更新，請重新整理確認。', 'warning');
    else notify('刪除結果尚未確認', '連線暫時中斷，請重新整理確認後再操作。');
  }
};

// --- Add Sessions (per-course) ---
const openAddSessionsForCourse = (course, student) => {
  if (addSessionsSubmitting.value) return;
  if (isTrialCourse(course)) {
    goToTrialConversion(course);
    return;
  }
  if (isTutoringCourse(course) && isPackageMember(course)) {
    alert('此輔導課屬於共用方案，不能從這裡延續或續課；請先確認方案設定。');
    return;
  }
  if (course?.payment_type === 'monthly' && !isTutoringCourse(course)) {
    renewMonthlyTargetCourse.value = course;
    renewMonthlyForm.value = {
      student_name: students.value.find(s => s.id === course.student_id)?.name || '—',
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
    loadRenewMonthlyPreview();
    return;
  }
  selectedStudent.value = student ?? students.value.find(s => s.id === course.student_id);
  selectedCourse.value = course;
  addSessionsError.value = '';
  addSessionCount.value = 8;
  addSessionPrice.value = renewalSessionPrice(course);
  newBatch.value = renewalAssignment(course, props.branchId);
  addSessionStartDate.value = ymdInTaipei();
  tutoringEndDate.value = '';
  if (isTutoringCourse(course)) {
    const end = String(course?.end_date || course?.EndDate || '').slice(0, 10);
    if (end) {
      const next = new Date(`${end}T12:00:00`);
      next.setDate(next.getDate() + 1);
      const nextDate = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-${String(next.getDate()).padStart(2, '0')}`;
      if (nextDate > addSessionStartDate.value) addSessionStartDate.value = nextDate;
    }
  }
  showSessionsModal.value = true;
};

const renewals = useRenewalSelection({
  props, active: studentsPageActive, token: getAccessToken, request: authedFetch,
  consume: () => emit('clear-initial-student'), refresh: loadAllStudentCourses,
  close: () => { showSessionsModal.value = false; },
  open(course) {
    if (!pageLifetime.active || addSessionsSubmitting.value || showSessionsModal.value) return false;
    openAddSessionsForCourse(course, { id: course.student_id, name: course.student_name });
    return showSessionsModal.value;
  },
});
function closeSessionForm() {
  if (addSessionsSubmitting.value || renewals.checking) return;
  if (renewals.scope) renewals.stop();
  else showSessionsModal.value = false;
}
function closeRenewalNotice() {
  if (renewals.summary) renewals.summary = '';
  else renewals.stop();
}
async function checkRenewalResult() {
  const message = await renewals.recheck();
  if (message) addSessionsError.value = message;
}
const closeRenewMonthlyModal = () => {
  if (renewMonthlySubmitting.value) return;
  renewMonthlyPreviewRequestId.value += 1;
  showRenewMonthlyModal.value = false;
  renewMonthlyTargetCourse.value = null;
};

const submitAddSessions = async () => {
  if (addSessionsSubmitting.value || renewals.uncertain || renewals.loading || renewals.problem) return;
  const scope = renewals.scope;
  if (!selectedCourse.value) return;
  addSessionsError.value = '';
  const course = { ...selectedCourse.value };
  const submittedStudent = selectedStudent.value ? { ...selectedStudent.value } : null;
  const submittedBranch = props.branchId;
  const submittedCount = Number(addSessionCount.value);
  const submittedPrice = addSessionPrice.value;
  const form = newBatch.value;
  const replacement = form.replacement;
  const times = form.day_time_slots?.map(slot => ({ ...slot }));
  const review = beginRenewalReview();
  const owns = () => review.owns() && !scope?.signal.aborted && pageLifetime.active && studentsPageActive.value && showSessionsModal.value && props.branchId === submittedBranch
    && selectedCourse.value?.id === course.id && newBatch.value === form;
  const submittedStart = addSessionStartDate.value;
  const submittedEnd = tutoringEndDate.value;
  const tutoring = isTutoringCourse(course);
  if (isTutoringCourse(course) && isPackageMember(course)) {
    alert('共用方案輔導課不支援此延續流程；未變更方案堂數。');
    return;
  }
  if (!Number.isInteger(submittedCount) || submittedCount <= 0) {
    addSessionsError.value = '請輸入正確堂數';
    return;
  }
  if (!isPackageMember(course) && !submittedStart) {
    addSessionsError.value = '請選擇新批次開始日期';
    return;
  }
  const timeError = isPackageMember(course) ? '' : renewalTimeError(times);
  if (timeError) {
    addSessionsError.value = timeError;
    return;
  }
  if (!isPackageMember(course) && submittedPrice != null && (!Number.isFinite(submittedPrice) || submittedPrice < 0)) {
    addSessionsError.value = '請輸入有效的單堂費用';
    return;
  }

  if (isTutoringCourse(course) && course.payment_type === 'monthly' && !submittedEnd) {
    alert('請選擇下一期結束日期');
    return;
  }
  addSessionsSubmitting.value = true;
  try {
    if (isPackageMember(course)) {
      const saved = await changePackage('add', submittedCount, owns);
      if (!saved || !owns()) return;
      toastRef.value?.show?.({ ...saved, variant: 'success', durationMs: 7000 });
      showSessionsModal.value = false;
      await loadAllStudentCourses();
      if (props.branchId !== submittedBranch || !studentsPageActive.value || newBatch.value !== form) return;
      if (submittedStudent?.id && selectedStudent.value?.id === submittedStudent.id) await loadStudentCourses(submittedStudent.id);
      return;
    }

    const token = await getAccessToken();
    if (!token) {
      alert('請重新登入後再試');
      return;
    }

    if (!owns()) return;
    if (tutoring) {
      const res = await authedFetch('/api/v1/student-classes/' + course.id + '/continue-tutoring', {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          sessions: submittedCount, start_date: submittedStart,
          ...(course.payment_type === 'monthly' ? { end_date: submittedEnd } : {}),
        }),
      }, token);
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(Object.values(json?.errors || {}).flat().join(' ') || json?.message || '操作失敗');
      const newCourse = json?.new_course || {};
      if (props.branchId !== submittedBranch || selectedCourse.value?.id !== course.id) return;
      showSessionsModal.value = false;
      await loadAllStudentCourses();
      if (submittedStudent?.id) await loadStudentCourses(submittedStudent.id);
      const period = newCourse.end_date
        ? `${newCourse.start_date} ～ ${newCourse.end_date}`
        : `${newCourse.start_date} 起`;
      const scheduleHint = Number(newCourse.created_sessions) === 0
        ? '尚未排課，請至行事曆逐堂安排。'
        : `已排 ${newCourse.created_sessions} 堂。`;
      alert(`${json.message}\n${period}；${scheduleHint}`);
      return;
    }
    const studentName = submittedStudent?.name || '';
    const newCourse = await submitRenewalBatch({
      course: { ...course, student_name: studentName, subject_name: getStudentCourseSubjectDisplayLabel(course) },
      body: {
        sessions: submittedCount, start_date: submittedStart,
        ...(times ? { day_time_slots: times } : {}),
        ...(submittedPrice == null ? {} : { price_per_session: submittedPrice }),
      },
      token, replacement, owns, scope, request: authedFetch, ask: review.ask,
    });
    if (!newCourse || props.branchId !== submittedBranch) return;
    if (scope) {
      if (owns()) void renewals.advance(true);
      return;
    }
    const current = owns();
    if (current) showSessionsModal.value = false;
    await loadAllStudentCourses();
    if (props.branchId !== submittedBranch || !current || newBatch.value !== form) return;
    if (submittedStudent?.id) await loadStudentCourses(submittedStudent.id);
    if (props.branchId !== submittedBranch || !studentsPageActive.value || newBatch.value !== form) return;
    if (submittedStudent?.id) selectStudentCourse(submittedStudent.id, newCourse.id);
    toastRef.value?.show?.({
      title: '已建立續課批次', variant: 'success',
      description: formatRenewSuccessMessage({
        kind: 'purchase', studentName, subject: course?.subject_name || course?.subject || '',
        sessions: newCourse.session_count, scheduled: newCourse.created_sessions, firstDate: newCourse.first_session_date, lastDate: newCourse.last_session_date,
      }),
    });
  } catch (e) {
    if (isPackageMember(course) && (!owns() || packageHistory.value.error === e?.message)) return;
    if (scope && !owns()) return;
    if (scope && e?.recheck) renewals.hold(e.recheck);
    if (props.branchId === submittedBranch && newBatch.value === form) addSessionsError.value = e?.message || '操作失敗，請稍後再試。';
  } finally {
    addSessionsSubmitting.value = false;
  }
};

const submitRenewMonthly = async (endDate) => {
  const course = renewMonthlyTargetCourse.value;
  if (!course?.id) return;
  if (renewMonthlySubmitting.value) return;
  if (!monthlyRenewal.canSubmit(renewMonthlyForm.value, endDate)) { alert(RENEW_NEED_PREVIEW_ALERT); return; }
  if (!endDate) { alert('請選擇新到期日或延長月數'); return; }
  renewMonthlySubmitting.value = true;
  try {
    const result = await monthlyRenewal.submit(course, endDate);
    if (result.status === 'no-token') { alert('請重新登入後再試'); return; }
    if (result.status === 'error') { alert(result.message); return; }
    showRenewMonthlyModal.value = false;
    alert(formatRenewSuccessMessage({
      kind: 'monthly',
      studentName: selectedStudent.value?.name || students.value.find((s) => s.id === course.student_id)?.name || '',
      subject: course?.subject_name || course?.subject || '',
    }));
    await loadAllStudentCourses();
  } catch (e) {
    alert('續約失敗：' + (e?.message || '請稍後再試'));
  } finally {
    renewMonthlySubmitting.value = false;
  }
};

// --- CSV Import ---
const openImportDialog = () => {
  importInput.value?.click();
};

// Header-only template: it documents the accepted import shape without
// shipping placeholder student data that could be accidentally imported.
const downloadImportTemplate = () => {
  const csv = '\uFEFF學生姓名,年級,學校,手機\r\n';
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = '學生名單匯入範例.csv';
  link.click();
  URL.revokeObjectURL(url);
};

const importStudents = async (event) => {
  const file = event.target.files[0];
  if (!file) return;
  if (!props.branchId) {
    alert('請先在左下角切換分校，再進行匯入');
    event.target.value = '';
    return;
  }

  try {
    const token = await getAccessToken();
    if (!token) {
      alert('請重新登入後再試');
      return;
    }

    const formData = new FormData();
    formData.append('file', file);
    formData.append('branch_id', String(props.branchId));

    const res = await authedFetch('/api/v1/students/import', {
      method: 'POST',
      headers: {},
      body: formData
    }, token);
    const json = await res.json().catch(() => ({}));

    if (!res.ok) {
      const msg = json?.error || json?.job?.ErrorLog || json?.message || '匯入失敗';
      alert(typeof msg === 'string' ? msg : '匯入失敗');
      return;
    }

    if (json?.job?.Status === 'failed') {
      const msg = json?.error || json?.job?.ErrorLog || json?.message || '匯入失敗';
      alert(typeof msg === 'string' ? msg : '匯入失敗');
      return;
    }

    const result = json?.result || {};
    const created = Number(result?.created || 0);
    const updated = Number(result?.updated || 0);
    const skipped = Number(result?.skipped || 0);
    const errors = Array.isArray(result?.errors) ? result.errors : [];
    const warnings = Array.isArray(result?.warnings) ? result.warnings : [];
    const lowConfidence = Number(result?.low_confidence_matches || 0);

    const lines = [
      '匯入完成',
      `新增：${created} 筆`,
      `更新：${updated} 筆`,
      `略過：${skipped} 筆`,
      `低信心比對（無手機）：${lowConfidence} 筆`,
    ];

    if (warnings.length > 0) {
      lines.push('', `警告（前 ${Math.min(3, warnings.length)} 筆）：`);
      warnings.slice(0, 3).forEach(w => lines.push(`- ${w}`));
    }
    if (errors.length > 0) {
      lines.push('', `錯誤（前 ${Math.min(3, errors.length)} 筆）：`);
      errors.slice(0, 3).forEach(err => lines.push(`- ${err}`));
    }

    alert(lines.join('\n'));
    await loadStudents();
  } catch (e) {
    alert('匯入失敗：' + (e?.message || '請稍後再試'));
  } finally {
    event.target.value = '';
  }
};

watch(() => props.branchId, (branch, previous) => {
  if (Number(branch) !== Number(previous)) {
    pairingStudent.value = null;
    // A same-campus refresh can keep its rows. A new campus never inherits them, even on failure.
    students.value = [];
    studentsLoaded.value = false;
    branchStudentTotal.value = 0;
    expandedId.value = null;
    selectedStudentIds.value = [];
    timelineStudent.value = null;
    teachers.value = [];
    showSessionsModal.value = false;
  }
  loadStudents(); loadTeachers(); loadAllStudentCourses(); void loadPartnerCampuses();
});
watch(() => [props.initialStudentId, props.initialCourseId, props.initialStudentIntent], async () => {
  handledInitialFocusKey.value = null;
  // A kept-alive list may still carry filters/search from before. An explicit jump to a student missing from
  // that filtered list resets them to the defaults and reloads first (ordinary page switches keep filters).
  const targetId = Number(props.initialStudentId);
  const inList = students.value.some((s) => Number(s?._laravelId ?? s?.id ?? 0) === targetId);
  if (targetId > 0 && !inList && hasStudentFilters.value) {
    filters.value = { search: '', grade: '', status: 'active' };
    await loadStudents();
  }
  focusInitialStudent();
}, { immediate: true });
watch(students, focusInitialStudent, { flush: 'post' });
watch(displayStudents, () => {
  syncSelectedStudentIdsWithCurrentList();
  if (expandedId.value != null && !displayStudents.value.some((s) => s.id === expandedId.value)) {
    expandedId.value = null;
  }
});
onMounted(async () => {
  loadStudents(); loadTeachers(); loadAllStudentCourses(); void loadPartnerCampuses();
  try { const opts = await fetchSubjectOptions({ branchId: props.branchId }); if (opts.length > 0) subjectOptions.value = opts; } catch { /* keep defaults */ }
});
</script>
