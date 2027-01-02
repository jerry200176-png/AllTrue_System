<template>
  <Tabs v-model="viewMode" class="tw:block">
    <div v-if="calendarLoadError && !calendarLoading" class="calendar-state-error" role="alert">
      <span class="material-symbols-outlined" aria-hidden="true">error</span>
      <span>{{ calendarLoadError }}</span>
      <Button type="button" variant="outline" class="calendar-retry-btn tw:ml-auto" :class="control.row" @click="reloadCalendarData">重試</Button>
    </div>
    <!-- Top Bar -->
    <div class="smart-cal-top" data-guide="calendar-header">
      <PageHeader :title="isTeacher ? '我的課表' : '班級行事曆 / 課表'">
        <template #context>
          <span>排課與調課</span> ·
          <span aria-live="polite">{{ currentCalendarViewLabel }} · {{ headerRangeLabel }} · {{ headerCourseCount }} 堂</span>
        </template>
        <template #actions>
          <Button v-if="!isTeacher" type="button" variant="outline" :class="control.page" @click="showCalendarPrint = true">
            <Printer aria-hidden="true" />
            列印課表
          </Button>
          <TabsList aria-label="課表檢視方式" class="tw:h-auto">
            <TabsTrigger
              v-for="tab in viewTabs"
              :key="tab.value"
              :value="tab.value"
              class="tw:min-h-11 tw:px-3 tw:text-tpl-body"
            >
              {{ tab.label }}
            </TabsTrigger>
          </TabsList>
          <span class="calendar-feedback">
            <Button type="button" variant="outline" size="icon" :class="control.pageIcon"
              data-calendar-feedback data-private-clicks
              aria-label="提供意見與建議" title="提供意見與建議" @click="openCalendarFeedback">
              <MessageSquarePlus aria-hidden="true" />
            </Button>
          </span>
        </template>
      </PageHeader>
      <details v-if="!isTeacher" class="calendar-process-disclosure">
        <summary>
          <span class="material-symbols-outlined" aria-hidden="true">route</span>
          <span class="calendar-process-disclosure__title">排課處理流程</span>
          <span class="calendar-process-disclosure__hint">新增排課用快速排課；既有課程先點課卡</span>
          <span class="material-symbols-outlined" aria-hidden="true">expand_more</span>
        </summary>
        <OperationsQuickStart
          compact
          eyebrow="排課處理流程"
          heading="先選工作，再操作課表"
          description="新增排課請用快速排課。要改時間或老師，請點課卡。"
          :current-id="calendarWorkflowIntent"
          :steps="calendarFlowSteps"
          @select="selectCalendarFlowStep"
        />
      </details>
      <p v-if="!isTeacher && calendarWorkflowHint" class="calendar-workflow-hint" role="status">{{ calendarWorkflowHint }}</p>
      <p v-if="!isTeacher && calendarFocusMessage" class="calendar-focus-context" role="status">
        <span class="material-symbols-outlined" aria-hidden="true">my_location</span>
        <span>{{ calendarFocusMessage }}</span>
        <button type="button" @click="clearCalendarFocus">清除定位</button>
      </p>
      <div v-if="viewMode === 'week'" class="smart-cal-toolbar" data-guide="calendar-toolbar">
        <div class="toolbar-row toolbar-row-primary">
          <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5" role="group" aria-label="日期導覽">
            <Button type="button" variant="outline" :class="control.pageIcon" @click="stepDate(-1)" :aria-label="isWeekOverview ? '上一週' : '前一天'" :title="isWeekOverview ? '上一週' : '前一天'">
              <ChevronLeft aria-hidden="true" />
            </Button>
            <Button type="button" variant="outline" :class="control.row" @click="focusCalendarToday" aria-label="回到今天的課表">今天</Button>
            <Button type="button" variant="outline" :class="control.pageIcon" @click="stepDate(1)" :aria-label="isWeekOverview ? '下一週' : '後一天'" :title="isWeekOverview ? '下一週' : '後一天'">
              <ChevronRight aria-hidden="true" />
            </Button>
            <input
              id="calendar-jump-date"
              v-model="jumpToDate"
              type="date"
              class="jump-date-input tw:h-11 tw:max-w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2 tw:text-tpl-caption tw:text-foreground"
              aria-label="選擇日期"
              @change="jumpToDateWeek()"
            />
          </div>
          <div v-if="!isTeacher" class="tw:flex tw:gap-1" role="group" aria-label="日／週檢視">
            <Button type="button" :aria-pressed="!isWeekOverview" :variant="!isWeekOverview ? 'default' : 'outline'" :class="control.row" @click="isWeekOverview = false">日檢視</Button>
            <Button type="button" :aria-pressed="isWeekOverview" :variant="isWeekOverview ? 'default' : 'outline'" :class="control.row" @click="isWeekOverview = true">週檢視</Button>
          </div>
        </div>
        <details v-if="!isTeacher" class="calendar-secondary-controls-disclosure">
          <summary class="calendar-secondary-controls-summary">
            <span class="material-symbols-outlined" aria-hidden="true">tune</span>
            <span class="calendar-secondary-controls-summary__title">篩選與更多操作</span>
            <span class="calendar-secondary-controls-summary__hint">教室、老師、學生與排課工具</span>
            <span class="calendar-secondary-controls-summary__status">{{ calendarSecondaryControlsSummary }}</span>
            <span class="material-symbols-outlined calendar-secondary-controls-summary__icon" aria-hidden="true">expand_more</span>
          </summary>
          <div class="toolbar-row toolbar-row-secondary">
            <div class="toolbar-secondary-line toolbar-secondary-line--meta">
              <div class="toolbar-secondary-meta">
                <span class="week-stat">本日 <b>{{ getDayCourseCount(selectedDow) }}</b> 堂 / 本週 <b>{{ weekCourseCount }}</b> 堂</span>
                <span class="rc-legend"><template v-for="b in LESSON_STATUS_LEGEND" :key="b.kind"><span class="rc-tag" :class="`rc-${b.kind}`" aria-hidden="true">{{ b.label }}</span>{{ b.text }} </template><span class="rc-tag rc-eval-missing" aria-hidden="true">評</span>未填評量</span>
                <span v-if="viewMode === 'day'" class="rc-legend capacity-legend" title="每格右上角顯示：此時段學生人數 / 班型上限">
                  <span class="capacity-legend-label">班型容量</span>
                  <span class="capacity-legend-chip capacity-legend-chip--ok">1/3</span>可加
                  <span class="capacity-legend-chip capacity-legend-chip--warn">2/3</span>剩 1 位
                  <span class="capacity-legend-chip capacity-legend-chip--full">3/3</span>已滿
                </span>
                <span v-if="!isWeekOverview" class="rc-legend cross-campus-legend" title="紅色虛線表示老師在其他分校已有滿席課程，僅供提示">
                  <span class="cross-campus-legend-chip" aria-hidden="true"></span>跨校忙碌
                </span>
              </div>
            </div>
            <div class="toolbar-secondary-line toolbar-secondary-line--filters">
              <div class="toolbar-secondary-mid">
                <div class="toolbar-filters">
                  <select v-model="roomFilter" class="toolbar-room-select tw:h-11 tw:max-w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:text-tpl-caption tw:text-foreground" title="依教室篩選老師欄" aria-label="依教室篩選">
                    <option value="">全部教室</option>
                    <option v-for="r in allRoomOptions" :key="r.id" :value="r.id">{{ r.name }}</option>
                  </select>
                  <Input v-model="teacherSearch" type="search" class="tw:h-11 tw:basis-36 tw:grow tw:text-tpl-caption" placeholder="搜尋老師…" aria-label="搜尋老師" autocomplete="off" />
                  <Input v-model="studentSearch" type="search" class="tw:h-11 tw:basis-36 tw:grow tw:text-tpl-caption" placeholder="搜尋學生…" aria-label="搜尋學生" autocomplete="off" />
                  <Button
                    v-if="featureSubstituteV2 && !isTeacher"
                    type="button"
                    variant="outline"
                    :class="control.row"
                    title="老師請假一次處理當日多堂代課"
                    @click="openTeacherLeaveBatch()"
                  >老師請假</Button>
                  <label
                    v-if="!isWeekOverview && !isTeacher"
                    class="filter-toggle toolbar-hide-empty-toggle"
                    title="開啟後只顯示今日有排課的老師欄；此模式下無法點空格快速排課"
                  >
                    <input type="checkbox" v-model="hideEmptyTeacherColumns" />
                    <span>只看有課老師</span>
                  </label>
                </div>
                <!-- #740 Step 4c：老師篩選 chips 剝離為 presentational 元件 -->
                <WeekTeacherChips
                  v-if="visibleTeachers.length > 1 && teacherChips.length > 0 && !isTeacher"
                  :teachers="teacherChips"
                  :selected-ids="selectedTeacherChipIds"
                  @toggle="toggleTeacherSelection"
                  @clear="clearTeacherSelection"
                />
              </div>
              <div class="toolbar-secondary-actions">
                <Button type="button" variant="outline" :class="control.row" @click="showRoomManager = !showRoomManager" title="管理教室">教室</Button>
                <Button type="button" :class="control.row" data-guide="calendar-quick-add" @click="openQuickAdd">快速排課</Button>
                <Button v-if="canHoldTrials" type="button" variant="outline" :class="control.row" data-testid="calendar-trial-hold" @click="openHoldDialog({ hold_date: ymdOfDow(selectedDow) })">試聽暫留</Button>
                <SchedulingNotesDialog v-if="!isTeacher" :branch-id="props.branchId" :get-token="getToken" :button-class="control.row" />
              </div>
            </div>
          </div>
        </details>
      </div>

      <!-- Room Manager Panel -->
      <div v-if="showRoomManager && !isTeacher && viewMode === 'week'" class="room-manager-panel">
        <div class="room-manager-header">
          <h3>教室管理</h3>
          <button type="button" class="icon-btn" @click="showRoomManager = false" title="關閉">✕</button>
        </div>
        <div class="room-manager-body">
          <table v-if="roomList.length > 0" class="room-table">
            <thead><tr><th>名稱</th><th>容量（最多幾位老師）</th><th>操作</th></tr></thead>
            <tbody>
              <tr v-for="r in roomList" :key="r.id">
                <td>{{ r.name }}</td>
                <td>{{ r.capacity }}</td>
                <td>
                  <button class="room-action-btn" @click="editRoom(r)">編輯</button>
                  <button class="room-action-btn danger" @click="deleteRoom(r)">刪除</button>
                </td>
              </tr>
            </tbody>
          </table>
          <p v-else class="room-empty-hint">尚未設定教室，請新增教室以啟用教室容量檢查。</p>
          <div class="room-form">
            <input v-model="roomForm.name" type="text" placeholder="教室名稱" aria-label="教室名稱" class="room-input" />
            <input v-model.number="roomForm.capacity" type="number" min="1" placeholder="容量" aria-label="教室容量" class="room-input" style="width: 80px;" />
            <button type="button" class="btn-primary btn-sm" @click="saveRoom">{{ editingRoomId ? '更新' : '新增' }}</button>
            <button v-if="editingRoomId" type="button" class="btn-secondary btn-sm" @click="cancelRoomEdit">取消</button>
          </div>
        </div>
      </div>
    </div>

    <!-- ===== VIEW: Teacher Grid (main view) ===== -->
    <TabsContent value="week" class="week-view">
      <!-- 載入中以 overlay 骨架呈現，不推動版面（避免 layout shift） -->
      <div v-if="calendarLoading" class="calendar-loading-overlay" role="status" aria-live="polite" aria-busy="true">
        <span class="tw:sr-only">載入課表中</span>
        <div class="calendar-loading-rows tw:grid tw:gap-2" aria-hidden="true">
          <Skeleton v-for="row in 8" :key="row" class="tw:h-7 tw:last:w-3/4 tw:motion-reduce:animate-none" />
        </div>
      </div>

      <!-- ── Day View (default) ── -->
      <template v-if="!isWeekOverview">
        <!-- #740 Step 4b：日分頁列剝離為 presentational 元件 DayTabsBar -->
        <DayTabsBar :tabs="dayTabs" :active-idx="selectedDayIdx" @select="selectedDayIdx = $event" />
        <div ref="dayGridScrollEl" class="teacher-grid-wrapper" data-guide="calendar-grid">
          <div v-if="!calendarLoading && visibleTeachers.length === 0" class="teacher-empty">
            <template v-if="hideEmptyTeacherColumns && !isWeekOverview">
              <strong class="tw:text-tpl-body tw:text-foreground">今日無已排課老師</strong>
              <p class="tw:my-2 tw:text-tpl-caption tw:text-tpl-secondary">可關閉「只看有課老師」以顯示全部老師欄並快速排課。</p>
              <Button type="button" variant="outline" :class="control.row" @click="hideEmptyTeacherColumns = false">顯示全部老師</Button>
            </template>
            <template v-else>
              目前無老師資料，請先在「學生管理」中建立課程並指派老師。
            </template>
          </div>
          <div v-else :class="['teacher-grid', { 'teacher-grid-compact': isTeacherGridCompact }]" :style="gridTemplateStyle">
            <div class="time-col">
              <div class="col-header-blank"></div>
              <div v-for="h in hours" :key="h" class="time-label">{{ String(h).padStart(2, '0') }}:00</div>
            </div>
            <div v-for="teacher in dayViewTeacherColumns" :key="teacher.id" class="teacher-col">
              <!-- #740 Step 4a：老師欄表頭剝離為 presentational 元件 -->
              <TeacherColumnHeader
                :name="teacher.username"
                :room="teacher.roomLabel"
                :color="getTeacherColor(teacher.id)"
                :text-color="getTeacherOnColor(teacher.id)"
                :editable="isDirectorRole(props.userRole)"
                @pick="saveTeacherColor(teacher.alias_ids?.length ? teacher.alias_ids : [teacher.id], $event)"
                :compact="isTeacherGridCompact"
              />
              <div v-for="h in hours" :key="h" class="slot"
                :class="{
                  'no-click': isTeacher,
                  'slot-room-full': isSlotRoomFull(selectedDow, h),
                  'slot-cross-campus-busy': isCrossCampusBusyAt(teacher.id, h),
                  'drag-over': !isTeacher && dragOverSlot && dragOverSlot.teacherId === teacher.id && dragOverSlot.h === h
                }"
                :title="crossCampusBusyTitle(teacher.id, h)"
                @click="!isTeacher && onSlotClick(selectedDow, h, selectedDateStr, teacher.id)"
                @dragover.prevent="!isTeacher && (dragOverSlot = { teacherId: teacher.id, h })"
                @dragleave="dragOverSlot = null"
                @drop.prevent="!isTeacher && onSlotDrop(selectedDow, h, selectedDateStr, teacher.id)"
              >
                <span
                  v-if="getSlotOccupancy(teacher.id, selectedDow, h).count > 0"
                  class="capacity-badge"
                  :class="{ 'capacity-badge-compact': isTeacherGridCompact }"
                  :style="{ background: getSlotOccupancy(teacher.id, selectedDow, h).color }"
                  :title="getSlotOccupancy(teacher.id, selectedDow, h).tooltip"
                >{{ getSlotOccupancy(teacher.id, selectedDow, h).label }}</span>
                <CalendarCoursePreview
                  v-for="(course, cIdx) in getCoursesForTeacherAt(teacher.id, h)"
                  :key="course.id"
                  :course="course"
                  :date="selectedDateStr"
                  :preview-disabled="coursePreviewsBlocked"
                >
                  <div
                    :class="['course-block', { 'course-block--focused': focusedCalendarCourseId && focusedCalendarCourseId === courseIdOf(course), 'course-block--split': getCoursesForTeacherAt(teacher.id, h).length > 1 }]"
                    :style="getTeacherCourseBlockStyle(course, teacher.id, h, cIdx)"
                    data-private-clicks
                    :draggable="!isTeacher"
                    role="button"
                    tabindex="0"
                    :aria-label="getCourseAriaLabel(course, selectedDateStr, isTeacherGridCompact || getCoursesForTeacherAt(teacher.id, h).length > 1)"
                    @click.stop="onCourseClick(course, selectedDateStr, true)"
                    @keydown.enter.stop.prevent="onCourseClick(course, selectedDateStr, true)"
                    @keydown.space.stop.prevent="onCourseClick(course, selectedDateStr, true)"
                    @contextmenu.prevent="!isTeacher && onCourseRightClick(course, selectedDateStr, $event)"
                    @dragstart.stop="!isTeacher && onCourseDragStart(course, selectedDateStr, $event)"
                    @dragend="draggingCourse = null; dragOverSlot = null"
                  >
                    <!-- #740 Step 5：課程卡內容剝離為 presentational 元件（日檢視） -->
                    <CourseBlockContent
                      :course="course"
                      :badges="{ rollCall: rollCallBadge(course, selectedDateStr), evalMissing: evalBadge(course, selectedDateStr), teacherTag: null }"
                      :layout="{ compact: isTeacherGridCompact, splitSlot: getCoursesForTeacherAt(teacher.id, h).length > 1, splitCount: getCoursesForTeacherAt(teacher.id, h).length, firstBadge: (cIdx === 0 && getSlotOccupancy(teacher.id, selectedDow, h).count > 0) ? (isTeacherGridCompact ? 'compact' : 'full') : null }"
                    />
                  </div>
                </CalendarCoursePreview>
                <button
                  v-for="(hold, hIdx) in holdsForTeacherAt(teacher.id, h)"
                  :key="'hold-' + hold.id"
                  type="button"
                  class="trial-hold-block"
                  :style="holdDayStyle(hold, teacher.id, h, hIdx)"
                  :aria-label="`試聽暫留 ${hold.teacher_name} ${hold.start_time} 到 ${hold.end_time}`"
                  @click.stop="openHoldCancel(hold)"
                >試聽暫留 {{ hold.start_time }}–{{ hold.end_time }}</button>
              </div>
            </div>
          </div>
        </div>
      </template>

      <!-- ── Week Overview ── -->
      <template v-else>
        <div class="week-overview-grid-wrapper" data-guide="calendar-grid">
          <div v-if="!calendarLoading && (visibleTeachers.length === 0 || (isTeacher && filteredCourses.length === 0))" class="teacher-empty week-overview-empty">
            <template v-if="isTeacher">
              <strong class="tw:text-tpl-body tw:text-foreground">本週尚無排課紀錄</strong>
              <p class="tw:my-2 tw:text-tpl-caption tw:text-tpl-secondary">若有授課安排需求，請聯繫分校行政或主任。</p>
              <Button type="button" variant="outline" :class="control.row" @click="focusCalendarToday">回到今天</Button>
            </template>
            <template v-else>
              目前無符合條件的老師。請調整「教室」或「搜尋老師／學生」關鍵字。
            </template>
          </div>
          <div v-else class="week-overview-body">
            <div v-if="!isTeacher" class="week-overview-context-bar">
              <span class="week-overview-context-kicker">週檢視</span>
              <strong class="week-overview-context-name">{{ weekViewSelectedLabel }}</strong>
            </div>
            <div class="week-overview-grid">
            <div class="time-col">
              <div class="col-header-blank"></div>
              <div v-for="h in hours" :key="h" class="time-label">{{ String(h).padStart(2, '0') }}:00</div>
            </div>
            <div v-for="(dayName, idx) in dayNames" :key="idx" class="day-col" :class="{ 'day-col-is-today': isDateToday(idx + 1) }">
              <div class="day-col-header" :aria-current="isDateToday(idx + 1) ? 'date' : undefined" :class="{ 'day-col-today': isDateToday(idx + 1), 'day-col-selected': selectedDayIdx === idx }">
                <span class="day-col-name">{{ dayName }}</span>
                <span class="day-col-date" :class="{ 'day-col-date--today': isDateToday(idx + 1) }">
                  {{ getDisplayDateString(idx + 1) }}
                  <span v-if="isDateToday(idx + 1)" class="day-col-today-pill">今天</span>
                </span>
                <span v-if="getWeekTeacherDayCount(idx + 1) > 0" class="day-col-badge">{{ getWeekTeacherDayCount(idx + 1) }} 堂</span>
              </div>
              <div v-for="h in hours" :key="h" class="slot"
                :class="{
                  'slot-room-full': isSlotRoomFull(idx + 1, h),
                  'drag-over': !isTeacher && dragOverSlot && dragOverSlot.dow === (idx + 1) && dragOverSlot.h === h
                }"
                @click="!isTeacher && onSlotClick(idx + 1, h, getDisplayDateFull(idx + 1), weekViewTeacherIds.length === 1 ? weekViewTeacherIds[0] : '')"
                @dragover.prevent="!isTeacher && (dragOverSlot = { dow: idx + 1, h })"
                @dragleave="dragOverSlot = null"
                @drop.prevent="!isTeacher && onSlotDrop(idx + 1, h, getDisplayDateFull(idx + 1), weekViewTeacherIds.length === 1 ? weekViewTeacherIds[0] : '')"
              >
                <CalendarCoursePreview
                  v-for="(course, cIdx) in getCoursesForWeekCell(idx + 1, h)"
                  :key="course.id"
                  :course="course"
                  :date="getDisplayDateFull(idx + 1)"
                  :preview-disabled="coursePreviewsBlocked"
                >
                  <div
                    :class="['course-block', { 'course-block--focused': focusedCalendarCourseId && focusedCalendarCourseId === courseIdOf(course), 'course-block--split': getCoursesForWeekCell(idx + 1, h).length > 1 }]"
                    :style="getWeekCourseBlockStyle(course, idx + 1, h, cIdx)"
                    data-private-clicks
                    :draggable="!isTeacher"
                    role="button"
                    tabindex="0"
                    :aria-label="getCourseAriaLabel(course, getDisplayDateFull(idx + 1), getCoursesForWeekCell(idx + 1, h).length > 1, !isTeacher && weekViewTeacherIds.length !== 1)"
                    @click.stop="onCourseClick(course, getDisplayDateFull(idx + 1), true)"
                    @keydown.enter.stop.prevent="onCourseClick(course, getDisplayDateFull(idx + 1), true)"
                    @keydown.space.stop.prevent="onCourseClick(course, getDisplayDateFull(idx + 1), true)"
                    @contextmenu.prevent="!isTeacher && onCourseRightClick(course, getDisplayDateFull(idx + 1), $event)"
                    @dragstart.stop="!isTeacher && onCourseDragStart(course, getDisplayDateFull(idx + 1), $event)"
                    @dragend="draggingCourse = null; dragOverSlot = null"
                  >
                    <!-- #740 Step 5：課程卡內容剝離為 presentational 元件（週檢視，含老師標籤） -->
                    <CourseBlockContent
                      :course="course"
                      :badges="{ rollCall: rollCallBadge(course, getDisplayDateFull(idx + 1)), evalMissing: evalBadge(course, getDisplayDateFull(idx + 1)), teacherTag: !isTeacher && weekViewTeacherIds.length !== 1 ? { name: course.teacher_name, color: getTeacherColor(course.teacher_id), textColor: getTeacherOnColor(course.teacher_id) } : null }"
                      :layout="{ compact: false, splitSlot: getCoursesForWeekCell(idx + 1, h).length > 1, splitCount: getCoursesForWeekCell(idx + 1, h).length, firstBadge: null }"
                    />
                  </div>
                </CalendarCoursePreview>
                <button
                  v-for="(hold, hIdx) in holdsForWeekCell(idx + 1, h)"
                  :key="'hold-' + hold.id"
                  type="button"
                  class="trial-hold-block"
                  :style="holdWeekStyle(hold, idx + 1, h, hIdx)"
                  :aria-label="`試聽暫留 ${hold.teacher_name} ${hold.start_time} 到 ${hold.end_time}`"
                  @click.stop="openHoldCancel(hold)"
                >試聽暫留 {{ hold.start_time }}–{{ hold.end_time }}<template v-if="weekViewTeacherIds.length !== 1"> · {{ hold.teacher_name }}</template></button>
              </div>
            </div>
            </div>
          </div>
        </div>
      </template>
    </TabsContent>

    <!-- ===== VIEW: Teacher List (director only) ===== -->
    <TabsContent v-if="!isTeacher" value="teacher" class="teacher-view">
      <div v-if="teacherGroups.length === 0" class="teacher-empty">
        目前無排課資料，請先在「學生管理」中建立課程。
      </div>
      <SectionCard v-for="group in teacherGroups" :key="group.teacher_id" class="teacher-card tw:mb-4">
        <h3 class="tw:m-0">
          <Button
            :id="`teacher-toggle-${group.teacher_id}`"
            type="button"
            variant="ghost"
            class="teacher-card-header tw:h-auto tw:min-h-14 tw:w-full tw:justify-start tw:rounded-none tw:px-4 tw:py-3 tw:text-left"
            :aria-expanded="group.open"
            :aria-controls="`teacher-courses-${group.teacher_id}`"
            @click="group.open = !group.open"
          >
            <ChevronRight aria-hidden="true" :class="{ 'tw:rotate-90': group.open }" />
            <span aria-hidden="true" class="tw:size-3 tw:shrink-0 tw:rounded-full" :style="{ backgroundColor: getTeacherColor(group.teacher_id) }"></span>
            <span class="teacher-name tw:min-w-0 tw:whitespace-normal tw:break-words tw:text-tpl-list tw:font-bold">{{ group.teacher_name }}</span>
            <span class="tw:ml-auto tw:text-tpl-caption tw:text-tpl-secondary">{{ group.courses.length }} 堂</span>
          </Button>
        </h3>
        <div v-if="group.open" :id="`teacher-courses-${group.teacher_id}`" class="teacher-courses tw:border-t tw:border-border" role="region" :aria-labelledby="`teacher-toggle-${group.teacher_id}`">
          <table :class="[dataTable.table, dataTable.stackTable, 'tw:w-full tw:border-collapse']" :aria-label="`${group.teacher_name}的課程`">
            <thead :class="dataTable.stackHead">
              <tr>
                <th v-for="label in ['學生', '科目', '類型', '星期', '上課時間']" :key="label" scope="col" :class="dataTable.head">{{ label }}</th>
              </tr>
            </thead>
            <tbody :class="dataTable.stackBody">
              <tr v-for="c in group.courses" :key="c.id" :class="dataTable.stackRow">
                <td :class="[dataTable.name, dataTable.stackCell, 'tw:max-lg:whitespace-normal tw:break-words']">
                  <span :class="dataTable.stackLabel">學生</span>{{ c.student_name }}
                </td>
                <td :class="[dataTable.cell, dataTable.stackCell]">
                  <span :class="dataTable.stackLabel">科目</span>{{ courseSubject(c) }}
                  <span v-if="getWeekLabel(c.weeks)" :class="dataTable.sub">{{ getWeekLabel(c.weeks) }}</span>
                </td>
                <td :class="[dataTable.cell, dataTable.stackCell]">
                  <span :class="dataTable.stackLabel">類型</span>{{ classTypeLabel(c.class_type) }}
                </td>
                <td :class="[dataTable.cell, dataTable.stackCell]">
                  <span :class="dataTable.stackLabel">星期</span>{{ dayLabel(c.day_of_week) }}
                </td>
                <td :class="[dataTable.cell, dataTable.stackCell, dataTable.stackWide, 'tw:tabular-nums']">
                  <span :class="dataTable.stackLabel">上課時間</span>{{ c.start_time }} ~ {{ c.end_time }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </SectionCard>
    </TabsContent>

    <!-- ===== Quick Add / Edit Modal ===== -->
    <UniversalClassScheduler
      v-if="showModal && !editingCourseId"
      title="快速排課"
      submit-label="建立課程"
      :branch-id="props.branchId"
      :branch-name="props.branchName || currentBranchName"
      :partner-campuses="partnerCampuses"
      :students="schedulerStudents"
      :teachers="schedulerTeachers"
      :rooms="schedulerRooms"
      :initial-teacher-id="schedulerInitialTeacherId"
      :initial-start-time="modalForm.start_time"
      :initial-days-of-week="modalForm.days_of_week || []"
      :initial-calendar-ymd="modalForm.action_date || modalForm.first_class_date || ''"
      :initial-course-start-date="modalForm.course_start_date || ''"
      :initial-subject="modalForm.course_subject || ''"
      mode="create"
      @cancel="showModal = false"
      @success="handleUniversalSchedulerSuccess"
      @duplicate-course="handleSchedulerDuplicate"
    />

    <!-- Duplicate / overlap intercept：與課程管理／學生管理共用決策視窗，強制建立必帶 force_reason（#3738） -->
    <EnrollmentConflictDecisionModal
      :show="showDuplicateInterceptModal"
      :attempted-payment-type="String(interceptOriginalPayload?.payment_type || '')"
      :conflicts="duplicateConflicts"
      :class-type="String(interceptOriginalPayload?.class_type || '')"
      :can-manual-session="!isTeacher"
      :can-purchase="!isTeacher"
      :block-create="interceptOriginalPayload?.class_type === 'trial'"
      :submitting="forceSubmitting"
      :subject-label-fn="getSubjectLabel"
      @cancel="showDuplicateInterceptModal = false"
      @purchase="interceptGoToPurchase"
      @manual-session="(c) => { showDuplicateInterceptModal = false; openManualSessionInCourseMgmt(interceptOriginalPayload?.student_id, c.existing_course_id); }"
      @decision="forceCreateCourse"
    />

    <!-- #740 Modals：單堂檢視（SessionEdit） -->
    <CalendarSessionEditModal
      :show="showModal && !!editingCourseId"
      :form="modalForm"
      :rate-per2h="ratePer2h"
      :session="sessionEditSession"
      :options="sessionEditOptions"
      @close="showModal = false"
      @close-auto-focus="focusLessonFollowup"
      @leave="openLeaveModal"
      @reschedule="openLessonChange"
      @substitute="openSubstituteModal"
      @substitute-v2="openSubstituteV2Modal()"
      @show-cancel-confirm="openCancelConfirm"
      @dismiss-cancel-confirm="cancelState.show = false"
      @confirm-cancel="doConfirmCancelSession"
      @lesson-reduced="refreshAfterReduction" @refresh-lesson="refreshAfterReduction()"
      @restore-session="restoreCancelledSession"
      @open-move-contract="openMoveContract"
      @submit-move-contract="submitMoveContract"
      @delete-exception="deleteException"
      @cancel-makeup="cancelMakeupClass"
      @teacher-change="checkConflict"
      @goto-attendance="goToAttendanceFromSession"
      @all-lessons="openAllLessonsInCourseMgmt"
      @goto-learning="goToLearningFromSession"
      @goto-parent-messages="goToParentMessagesFromSession"
      @retry-evaluations="loadCourseEvalRecords(editingCourseId)"
      @history="showModal = false; historyOpen = true"
    />
    <SessionHistorySheet v-model:open="historyOpen" :session-id="historySessionId" />
    <ConfirmDialogHost />

    <!-- #740 Modals：請假 -->
    <TrialHoldDialog
      v-if="canHoldTrials"
      v-model:open="showHoldDialog"
      :token="holdToken"
      :campus-id="branchId"
      :teachers="schedulerTeachers"
      :prefill="holdPrefill"
      @created="onHoldCreated"
    />
    <ConfirmDialog
      :open="holdCancelOpen"
      title="取消這筆試聽暫留？"
      :description="holdToCancel ? `${holdToCancel.teacher_name}｜${holdToCancel.hold_date} ${holdToCancel.start_time}–${holdToCancel.end_time}${holdToCancel.note ? '｜' + holdToCancel.note : ''}\n要轉成正式試聽：到「招生詢問」安排試聽時，選這筆暫留。` : ''"
      confirm-label="取消暫留"
      cancel-label="保留"
      destructive
      :loading="holdCancelling"
      @update:open="(o) => { if (!holdCancelling) holdCancelOpen = o; }"
      @confirm="confirmCancelHold"
    />
    <CalendarLeaveModal
      data-calendar-lesson-followup
      :show="showLeaveModal"
      :form="leaveForm"
      :student-name="leaveDisplay.studentName"
      :subject-label="leaveDisplay.subjectLabel"
      :original-slot-label="leaveDisplay.originalSlot"
      :impact-preview="leaveImpactPreview" :preview-ready="leavePreviewReady"
      :preview-loading="leaveCascadePlanLoading" :preview-error="leavePreviewError"
      :error="leaveSubmitError" :submitting="leaveSubmitting"
      @close="closeLeaveModal"
      @submit="submitLeave" @retry-preview="refreshLeaveCascadePreview"
      @navigate="closeLeaveModal(); emit('navigate', $event)"
    />

    <!-- ===== PRD 9c058f19：代課 V2 Modal + Toast + 批次請假 ===== -->
    <SubstituteTeacherPickerModal
      data-calendar-lesson-followup
      v-if="featureSubstituteV2"
      ref="substituteV2PickerRef"
      v-model="showSubstituteV2Modal"
      :context="substituteV2Context"
      :teachers="teachers"
      :branch-name-map="branchNameMap"
      :fetch-availability="fetchTeacherAvailability"
      @submit="onSubstituteV2Submit"
    />
    <TeacherLeaveBatchModal
      v-if="featureSubstituteV2 && !isTeacher"
      v-model="showTeacherLeaveBatchModal"
      :prefill="teacherLeavePrefill"
      :branch-id="props.branchId"
      :teachers="teachers"
      :fetch-preview="previewTeacherLeaves"
      :submit-batch="batchSubstituteApi"
      :fetch-availability="fetchTeacherAvailability"
      @submitted="onBatchSubstituteSubmitted"
    />
    <ToastWithUndo ref="toastRef" />

    <!-- #740 Modals：舊版代課（feature flag 關閉時） -->
    <CalendarSubstituteLegacyModal
      data-calendar-lesson-followup
      :show="showSubstituteModal"
      :form="substituteForm"
      :student-name="substituteDisplay.studentName"
      :subject-label="substituteDisplay.subjectLabel"
      :session-slot-label="substituteDisplay.sessionSlot"
      :teachers="teachers || []"
      :submitting="substituteSubmitting"
      @close="showSubstituteModal = false"
      @submit="submitSubstitute"
    />

    <!-- #740 Modals：加課 -->
    <CalendarExtraLessonModal
      :show="showExtraModal"
      :form="extraForm"
      :student-options="studentSelectOptions"
      :subject-options="lessonSubjectOptions"
      :teachers="teachers || []"
      :new-end-time="computedExtraEndTime"
      :is-monthly="extraParentPaymentType === 'monthly'"
      :check="extraSessionCheck" :checking="extraSessionChecking" :check-error="extraSessionCheckError"
      :ready="extraSessionReady" :submitting="extraSubmitting" :can-renew="!isTeacher"
      @close="closeExtraModal" @renew="extraGoToPurchase"
      @submit="submitExtraLesson" @check="refreshExtraSessionCheck"
      @duration-change="onExtraFormTimeChange"
      @start-time-change="onExtraFormStartTimeChange"
    />

    <!-- #740 Modals：調課 -->
    <CalendarRescheduleModal
      data-calendar-lesson-followup
      :show="showRescheduleModal"
      :edit="editingLesson ? lessonEdit : null"
      :form="rescheduleForm"
      :student-name="rescheduleDisplay.studentName"
      :subject-label="rescheduleDisplay.subjectLabel"
      :original-slot-label="rescheduleDisplay.originalSlot"
      :new-end-time="computedRescheduleNewEnd"
      :preview="reschedulePreview"
      :time-options="timeOptions30"
      :error="rescheduleError"
      :submitting="rescheduleSubmitting || chainSubmitting || (editingLesson && lessonEdit.saving)"
      :submit-disabled="chainChoosing"
      @close="showRescheduleModal = false"
      @submit="editingLesson ? lessonEdit.submit() : submitReschedule()"
      @new-start-change="onRescheduleNewStartChange"
    >
      <RescheduleChainPanel v-if="chainVisible" v-bind="chainPanel" v-on="chainOn" />
    </CalendarRescheduleModal>

    <!-- ===== Right-click Context Menu ===== -->
    <div
      v-if="contextMenu.show"
      class="context-menu"
      :style="{ top: contextMenu.y + 'px', left: contextMenu.x + 'px' }"
      @click.stop
    >
      <button class="ctx-item" @click="onContextLeave">📋 請假</button>
      <button class="ctx-item ctx-cancel" @click="contextMenu.show = false">取消</button>
    </div>

    <CalendarPrintDialog
      :key="props.branchId"
      :pinned-rooms="roomDirectory.printable"
      :open="showCalendarPrint"
      :branch-id="props.branchId"
      :branch-name="props.branchName"
      :rooms="roomList"
      :teachers="teachers"
      :initial-date="selectedDateStr"
      @close="showCalendarPrint = false"
    />
  </Tabs>
</template>

<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { ref, shallowReactive, computed, onMounted, onUnmounted, onActivated, onDeactivated, watch, nextTick } from 'vue';
import { registerPageDiagnostics } from '@/lib/pageDiagnostics';
import { captureRequestScope } from '../lib/requestScope';
import { canReduceContract, isDirectorRole } from '../lib/roleCapabilities.js';
import { toCalendarEvalRecords } from '../lib/calendarEvalRecords.js';
import { ConfirmDialog } from '@/components/app-overlay';
import ConfirmDialogHost from '../components/course-management/ConfirmDialogHost.vue';
import { askConfirm } from '../composables/useConfirmDialog';
import { useToast } from '../composables/useToast';
import TrialHoldDialog from '../components/calendar/TrialHoldDialog.vue';
import { cancelTrialHold, getTrialHolds } from '../api.js';
import { holdBlockStyle, holdsInSlot, laneStyle } from '../lib/trialHolds.js';
import { ChevronLeft, ChevronRight, MessageSquarePlus, Printer } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader, SectionCard, control, dataTable } from '@/components/ui/page';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Skeleton } from '@/components/ui/skeleton';
import { supabase } from '../supabase';
import { SUBJECTS } from '../lib/constants';
import { getStudentCourseSubjectDisplayLabel as courseSubject } from '../lib/studentCourseSubjectDisplay.js';
import { fetchSubjectOptions } from '../lib/subjectsApi';
import { dedupeCalendarRowsByStudentSlot, mergeWeekCalendarOccurrences } from '../lib/calendarOccurrenceMerge';
import { hasLeaveExceptionForCourseDate } from '../lib/calendarExceptionMerge.js';
import { hasCrossCampusBusySlot, loadCrossCampusBusyByTeacher } from '../lib/crossCampusBusySlots.js';
import { resolveTeacherAliasIds, courseBelongsToTeacherAlias } from '../lib/teacherAliasMatch';
import { buildAttendanceNav, buildCourseMgmtOpsNav, buildManualSessionNav, buildStudentsCommercialNav } from '../lib/authoritativeMutationRoutes.js';
import { lessonStatusBadge, LESSON_STATUS_LEGEND } from '../lib/lessonStatusBadge.js';
import { buildForceOverrideFields, normalizeDuplicateConflicts } from '../lib/enrollmentConflictDecision.js';
import EnrollmentConflictDecisionModal from '../components/EnrollmentConflictDecisionModal.vue';
import {
  resolveCalendarDataFetchBoundsYmd,
  isRangeWithinFetchedBounds,
} from '../lib/calendarLoadPerformance';
import UniversalClassScheduler from '../components/UniversalClassScheduler.vue';
import { buildCreateTeacherOptions, isAssignableTeacher, resolveCreateTeacherId } from '../lib/courseTeacherOptions.js';
import OperationsQuickStart from '../components/OperationsQuickStart.vue';
import { createUniversalClassSchedule } from '../lib/universalSchedulerApi';
import { adoptionErrorType, trackWorkflowEvent } from '../lib/adoptionTelemetry.js';
import SubstituteTeacherPickerModal from '../components/substitute/SubstituteTeacherPickerModal.vue';

import TeacherLeaveBatchModal from '../components/substitute/TeacherLeaveBatchModal.vue';
import ToastWithUndo from '../components/substitute/ToastWithUndo.vue';
import TeacherColumnHeader from '../components/calendar/TeacherColumnHeader.vue';
import DayTabsBar from '../components/calendar/DayTabsBar.vue';
import WeekTeacherChips from '../components/calendar/WeekTeacherChips.vue';
import CourseBlockContent from '../components/calendar/CourseBlockContent.vue';
import CalendarCoursePreview from '../components/calendar/CalendarCoursePreview.vue';
import CalendarSessionEditModal from '../components/calendar/modals/CalendarSessionEditModal.vue';
import SessionHistorySheet from '../components/calendar/SessionHistorySheet.vue';
import CalendarLeaveModal from '../components/calendar/modals/CalendarLeaveModal.vue';
import CalendarRescheduleModal from '../components/calendar/modals/CalendarRescheduleModal.vue';
import RescheduleChainPanel from '../components/calendar/RescheduleChainPanel.vue';
import SchedulingNotesDialog from '../components/calendar/SchedulingNotesDialog.vue';
import CalendarSubstituteLegacyModal from '../components/calendar/modals/CalendarSubstituteLegacyModal.vue';
import CalendarExtraLessonModal from '../components/calendar/modals/CalendarExtraLessonModal.vue';
import CalendarPrintDialog from '../components/calendar/CalendarPrintDialog.vue';
import {
  fetchTeacherAvailability,
  fetchTeachersAvailability,
  previewTeacherLeaves,
  batchSubstitute as batchSubstituteApi,
} from '../lib/substituteApi.js';
import { resolveSessionRowForCell, resolveClickedSessionRow, exactSessionIdForCell, cancelTargetLabel, sameLessonAsConfirmed, lessonSnapshot } from '../lib/classSessionPick.js';
import { weeklyTemplateOccupiesHour } from '../lib/sessionOccurrenceFilter.js';
import { occupancyBadge, incomingClassConflict, TEACHER_SLOT_ABSOLUTE_MAX } from '../lib/slotOccupancy.js';
// #740 Step 1：純日期工具已剝離至 lib（Leaf-First / Pure Move），測試見 calendarDateUtils.test.js
import {
  formatLocalDate,
  getNextWeekdayYmd,
  getMondayOfMonthWeek,
  toYmd,
  addDays,
  getWeekNumberOfDate,
} from '../lib/calendarDateUtils.js';
// #740 Step 2：純格式化工具
import {
  classTypeLabel,
  courseCardTypeLabel,
  dayLabel,
  dayOfWeekFromDate,
  getWeekLabel,
  parseHour,
  normalizeTimeTo30,
  computeEndTime,
} from '../lib/calendarFormat.js';
import { calendarRoomDirectory, courseRoomKey, roomCaption, roomKey, roomNames, roomText, unknownRoomName } from '../lib/calendarRoomLabels.js';
import { resolveCalendarDropAction } from '../lib/calendarDropRouting.js';
// #740 Step 3：教師配色（有狀態 memo）
import { getTeacherCardColors, getTeacherColor, getTeacherOnColor, setTeacherColorChoices } from '../lib/teacherColor.js';
import { calendarViewLabel, formatCalendarRange, dayViewScrollTop } from '../lib/calendarViewDisplay.js';
import { useCalendarDataLoad } from '../composables/calendar/useCalendarDataLoad.js';
import { useCalendarLeaveExtra } from '../composables/calendar/useCalendarLeaveExtra.js';
import { useCalendarSubstitute } from '../composables/calendar/useCalendarSubstitute.js';
import { useExistingLessonReview } from '../composables/useExistingLessonReview';
import { useLessonChange, calendarLessonForm } from '../composables/calendar/useLessonChange';
import { useCalendarReschedule } from '../composables/calendar/useCalendarReschedule.js';
import { useRescheduleChain } from '../composables/calendar/useRescheduleChain.js';
import { useScheduleSentence } from '../composables/calendar/useScheduleSentence.js';
import { useSessionRecovery } from '../composables/useSessionRecovery.js';
import { usePartnerCampuses } from '../composables/usePartnerCampuses';
import { courseIdOf, normalizeNavigationId, resolveCalendarFocusCourse } from '../lib/workflowNavigationContext.js';
import { trackedFetch } from '../lib/loadingBar';

const props = defineProps({
  branchId: [String, Number],
  branchName: { type: String, default: '' },
  userRole: String,
  userId: [String, Number],
  initialTeacherId: [String, Number],
  initialStudentId: [String, Number],
  initialCourseId: [String, Number],
  initialDate: String,
  resetWeekToken: [String, Number],
  initialIntent: String,
  initialAction: { type: Object, default: null },
});
const emit = defineEmits(['clear-initial-teacher', 'clear-initial-intent', 'clear-initial-context', 'clear-initial-action', 'navigate']);

const isTeacher = computed(() => props.userRole === 'teacher');
const { partnerCampuses, currentBranchName, loadPartnerCampuses } = usePartnerCampuses(
  () => props.branchId,
  { enabled: () => isDirectorRole(props.userRole) },
);
const viewTabs = computed(() => [
  { value: 'week', label: '課表' },
  ...(isTeacher.value ? [] : [{ value: 'teacher', label: '老師清單' }]),
]);
const currentTeacherId = computed(() => {
  const raw = props.userId;
  if (raw == null || raw === '') return null;
  return String(raw);
});

const subjectOptions = ref([...SUBJECTS]);
async function loadSubjects() {
  try {
    const opts = await fetchSubjectOptions({ branchId: props.branchId });
    if (opts.length > 0) subjectOptions.value = opts;
  } catch { /* keep defaults */ }
}

const getToken = async () => {
  const { data: { session } } = await supabase.auth.getSession();
  return session?.access_token || null;
};

// Founder 2026-12-04: teacher colours a director picked. A failed load or save keeps what is on screen.
const teacherColorRequest = async (path = '', init = {}) => {
  try {
    const res = await trackedFetch(`/api/v1/calendar/teacher-colors${path}`, {
      ...init, headers: { Authorization: `Bearer ${await getToken()}`, Accept: 'application/json', 'Content-Type': 'application/json' },
    });
    if (res.ok) setTeacherColorChoices((await res.json()).colors);
  } catch { /* keep the colours on screen */ }
};
// One person can have several accounts merged into one column: the choice is saved for each of them.
const saveTeacherColor = async (teacherIds, color) => {
  for (const id of teacherIds) await teacherColorRequest(`/${id}`, { method: 'PUT', body: JSON.stringify({ color }) });
};
onMounted(() => teacherColorRequest());

// 檢視月份（可切換到其他月）
const now = new Date();
const displayYear = ref(now.getFullYear());
const displayMonth = ref(now.getMonth() + 1); // 1-12

// #740 Step 1：formatLocalDate / getNextWeekdayYmd / getMondayOfMonthWeek / toYmd /
// addDays / getWeekNumberOfDate 已剝離至 ../lib/calendarDateUtils.js（純函式 + 單元測試）。

// --- State ---
const viewMode = ref('week');
const displayWeek = ref(0);
const weekOffset = ref(0); // 上週/下週偏移
const jumpToDate = ref(formatLocalDate(new Date()));
// courses / exceptions / loaders → useCalendarDataLoad（#740 Step 7，見 getCalendarDataFetchBoundsYmd 之後）
const filterTeacherId = ref('');
const calendarWorkflowIntent = ref('');
const calendarWorkflowHint = ref('');
const calendarFlowSteps = computed(() => [
  { id: 'create', icon: 'event_available', title: '新增排課', description: '建立學生、老師與固定時段。', action: '快速排課' },
  { id: 'reschedule', icon: 'event_repeat', title: featureSubstituteV2 ? '調課或換老師' : '調課', description: '從要調整的課卡開始。', action: '選擇課堂' },
  ...(!featureSubstituteV2 ? [{ id: 'substitute', icon: 'swap_horiz', title: '換代課', description: '點課卡後指定代課老師。', action: '選擇老師' }] : []),
]);
const calendarWorkflowStarts = new Map();
function startCalendarWorkflow(step) {
  const startedAt = Date.now();
  calendarWorkflowStarts.set(step, startedAt);
  void trackWorkflowEvent('calendar', 'started', props.branchId, { step }, startedAt);
  return startedAt;
}
function finishCalendarWorkflow(step, phase = 'completed', meta = {}) {
  const startedAt = calendarWorkflowStarts.get(step);
  calendarWorkflowStarts.delete(step);
  void trackWorkflowEvent('calendar', phase, props.branchId, { step, ...meta }, startedAt);
}
function calendarWorkflowError(step, errorOrStatus) {
  finishCalendarWorkflow(step, 'error', { error_type: adoptionErrorType(errorOrStatus) });
}
function selectCalendarFlowStep(stepId) {
  startCalendarWorkflow(stepId);
  calendarWorkflowIntent.value = stepId;
  if (stepId === 'create') {
    calendarWorkflowHint.value = '';
    openQuickAdd();
  } else if (stepId === 'reschedule') {
    calendarWorkflowHint.value = featureSubstituteV2 ? '請點課卡，選「調課或換老師」。' : '請先在課表點選要調整的課，再選新的日期與時間。';
  } else if (stepId === 'substitute') {
    calendarWorkflowHint.value = '請先點選課程，再選換代課老師；如同時換時間，會一起送出。';
  }
}
const showModal = ref(false);
const historyOpen = ref(false); // 異動紀錄 sheet (#4529 C)
const historySessionId = ref(null); // the occurrence the user clicked, set in onCourseClick (not the base slot's session)
const openedFromCell = ref(false); // in-app #690: the clicked cell says which lesson it is, so nothing is guessed for it
const showCalendarPrint = ref(false);
const editingCourseId = ref(null);
/** 點擊的那一堂的實際日期（僅編輯單堂時有值），用於限定只能做請假/調課/加課 */
const editingActionDate = ref('');
const editingException = ref(null); // When editing a rescheduled/extra schedule, holds the exception object
const deletingException = ref(false);
const exceptionDeleteError = ref('');
const calendarToast = useToast();
const conflictWarning = ref('');
const courseEvalRecords = ref([]);
const evalRecordsStatus = ref('idle');
let latestEvalRecordsRequest = 0;

// Drag-to-reschedule state
const draggingCourse = ref(null); // { course, originalDate }
const dragOverSlot = ref(null);   // { dow, h }

// Cross-campus availability is a read-only presentation hint. It never
// participates in conflict checks or disables existing booking actions.
const crossCampusBusyByTeacher = ref({});
let crossCampusAvailabilityRequest = 0;

// Right-click context menu state
const contextMenu = ref({ show: false, x: 0, y: 0, course: null, date: null });

// Teacher-grid: selected day tab within the current week
const selectedDayIdx = ref((() => { const d = new Date().getDay(); return d === 0 ? 6 : d - 1; })());
const selectedDow = computed(() => selectedDayIdx.value + 1);
const selectedDateStr = computed(() => getDisplayDateFull(selectedDow.value));
const roomFilter = ref('');
const teacherSearch = ref('');
const studentSearch = ref('');
const focusedCalendarCourseId = ref(null);
const calendarFocusMessage = ref('');
const consumedCalendarFocusKey = ref('');

function calendarFocusKey() {
  return `${props.initialStudentId || ''}:${props.initialCourseId || ''}:${props.initialDate || ''}`;
}

function clearCalendarFocus() {
  focusedCalendarCourseId.value = null;
  calendarFocusMessage.value = '';
  consumedCalendarFocusKey.value = calendarFocusKey();
  emit('clear-initial-context');
}

function applyCalendarFocus() {
  const key = calendarFocusKey();
  if (key === '::' || key === consumedCalendarFocusKey.value || calendarLoading.value) return;
  if (!courses.value.length && !lastCalendarFetch.value && !filteredCourses.value.length) return;
  if (props.initialDate) {
    jumpToDateWeek(props.initialDate);
    // Let the normal week watcher fetch the new window. A result from the
    // previous week cannot prove the requested course is missing.
    if (lastCalendarFetch.value && !isRangeWithinFetchedBounds(getVisibleWeekRangeYmd(), lastCalendarFetch.value, props.branchId)) {
      return;
    }
  }
  consumedCalendarFocusKey.value = key;
  const target = { studentId: props.initialStudentId, courseId: props.initialCourseId };
  // Missing contracts can still have an authorized occurrence on the grid.
  const course = resolveCalendarFocusCourse(courses.value, target)
    ?? resolveCalendarFocusCourse(filteredCourses.value, target);
  if (!course) {
    focusedCalendarCourseId.value = null;
    studentSearch.value = '';
    calendarFocusMessage.value = target.studentId || target.courseId ? '通知對象目前不在這份課表，請重新整理或確認分校。' : ''; // a date alone names nobody
    emit('clear-initial-context');
    return;
  }
  focusedCalendarCourseId.value = props.initialCourseId ? courseIdOf(course) : null;
  studentSearch.value = course.student_name || '';
  const subject = focusedCalendarCourseId.value ? courseSubject(course) : '';
  calendarFocusMessage.value = `已定位：${course.student_name || '指定學生'}${subject ? `／${subject}` : ''}`;
  emit('clear-initial-context');
}
// 日檢視：是否隱藏「當日無課」的老師欄（純覽模式；開啟後無法點空格快速排課）
const HIDE_EMPTY_TEACHERS_KEY = 'smart_calendar_hide_empty_teachers';
const hideEmptyTeacherColumns = ref((() => {
  try { return localStorage.getItem(HIDE_EMPTY_TEACHERS_KEY) === '1'; }
  catch (e) { return false; }
})());
watch(hideEmptyTeacherColumns, (v) => {
  try { localStorage.setItem(HIDE_EMPTY_TEACHERS_KEY, v ? '1' : '0'); }
  catch (e) { /* ignore storage errors (private mode etc.) */ }
});

/** 工具列「搜尋學生」：與老師名、教室篩選並用時為 AND；日檢視僅看當天、週檢視／老師下拉看整週。 */
const courseMatchesStudentSearch = (c) => {
  const q = (studentSearch.value || '').trim().toLowerCase();
  if (!q) return true;
  let label = (c.student_name && c.student_name !== '—') ? String(c.student_name) : '';
  if (!label && c.student_id) {
    const fromCourse = courses.value.find((x) => x.student_id === c.student_id);
    if (fromCourse?.student_name && fromCourse.student_name !== '—') label = String(fromCourse.student_name);
    else {
      const fromList = allStudents.value.find((s) => s.id === c.student_id);
      label = fromList?.name ? String(fromList.name) : '';
    }
  }
  return label.toLowerCase().includes(q);
};

// Week Overview mode
const isWeekOverview = ref(isTeacher.value);
const weekViewTeacherIds = ref([]);
const weekViewTeacherIdSet = computed(() => new Set(weekViewTeacherIds.value.map(String)));
const weekViewExpandedTeacherIdSet = computed(() => {
  const expanded = new Set();
  weekViewTeacherIds.value.forEach((id) => {
    const selected = visibleTeachers.value.find((t) => String(t.id) === String(id));
    const aliases = Array.isArray(selected?.alias_ids) && selected.alias_ids.length > 0
      ? selected.alias_ids
      : [id];
    aliases.forEach((aliasId) => expanded.add(String(aliasId)));
  });
  return expanded;
});

function toggleTeacherSelection(teacherId) {
  const tid = String(teacherId);
  const idx = weekViewTeacherIds.value.findIndex(id => String(id) === tid);
  if (idx >= 0) {
    weekViewTeacherIds.value.splice(idx, 1);
  } else {
    weekViewTeacherIds.value.push(teacherId);
  }
}
function clearTeacherSelection() {
  weekViewTeacherIds.value = [];
}

// Room management
const roomList = ref([]);
// #5855: the pickers also offer the rooms of the same site (named with their campus); the room editor keeps roomList.
const pickerRoomList = ref([]);
const showRoomManager = ref(false);
const roomForm = ref({ name: '', capacity: 1 });
const editingRoomId = ref(null);
const schedulerStudents = computed(() => (
  (allStudents.value || []).map((s) => ({
    id: Number(s?.id ?? 0),
    name: s?.name || `#${s?.id ?? ''}`,
  })).filter((s) => Number.isFinite(s.id) && s.id > 0)
));
const studentSelectOptions = computed(() => (
  schedulerStudents.value.map((student) => ({
    value: student.id,
    label: student.name,
  }))
));
// Create-only picker: deactivated teachers are hidden (in-app #411). Existing-course
// edit flows keep using the full `teachers` list so historical teachers still show.
const schedulerTeachers = computed(() => buildCreateTeacherOptions(teachers.value));
// A cell under a deactivated/historical teacher column must not pre-select that
// teacher in create mode (in-app #411): once teachers have loaded, only ids in the
// create options pass through. While teachers are still loading the seed is kept
// so an active teacher is never discarded (#4157 review); the scheduler re-checks
// it against the options when they arrive.
const createTeacherSeedOptions = () => ({ loaded: teachersLoaded.value });
const schedulerInitialTeacherId = computed(() => resolveCreateTeacherId(modalForm.value.teacher_id, schedulerTeachers.value, createTeacherSeedOptions()));
const schedulerRooms = computed(() => (
  (pickerRoomList.value.length ? pickerRoomList.value : roomList.value || []).map((r) => ({
    id: Number(r?.id ?? 0),
    name: roomText(r?.name) || unknownRoomName,
  })).filter((r) => Number.isFinite(r.id) && r.id > 0)
));

const dayNames = ['週一', '週二', '週三', '週四', '週五', '週六', '週日'];
const hours = [8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22];
const dayGridScrollEl = ref(null);

/** 開始時間選項：08:00, 08:30, 09:00, ... 22:00（拖放調課與選單皆可選半點） */
const timeOptions30 = Array.from({ length: (22 - 8 + 1) * 2 }, (_, i) => {
  const h = 8 + Math.floor(i / 2);
  const m = (i % 2) * 30;
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
});
const settlementDayOptions = Array.from({ length: 31 }, (_, index) => index + 1);

const modalForm = ref({
  student_id: '', subject: 'Math', teacher_id: '', class_type: 'one_on_one',
  day_of_week: 1, days_of_week: [], start_time: '16:00', end_time: '18:00',
  duration_hours: 2, rate_per_30min: 500, sessions_purchased: 8,
  settlement_day: null, monthly_sessions: 4,
  first_class_date: '', // 首堂上課日期 (First Class Date)
  action_date: '' // The exact absolute date clicked
});

// Add watch for auto-calculation after selection
watch(() => modalForm.value.start_time, (newVal) => {
  if (newVal) {
    modalForm.value.end_time = computeEndTime(newVal, modalForm.value.duration_hours);
  }
});
watch(() => modalForm.value.duration_hours, (newVal) => {
  if (newVal) {
    modalForm.value.end_time = computeEndTime(modalForm.value.start_time, newVal);
  }
});

const ratePer2h = ref(2000);
function syncRatePer2hFromModel() {
  ratePer2h.value = modalForm.value?.rate_per_30min ?? 0;
}

// #740 Step 3：getTeacherColor（含 memo 快取 palette/teacherColorMap）已剝離至
// ../lib/teacherColor.js（含 Cache Hit/Miss 單元測試 teacherColor.test.js）。

// --- Helpers ---
// Follow-up dialogs still submit the compatibility key. Resolve their label
// only from the same student's course, including drag and context-menu actions.
function lessonDisplay(subject, form, courseId) {
  const id = normalizeNavigationId(courseId);
  const studentId = normalizeNavigationId(form?.student_id);
  // A projected lesson may have no contract or key. Its name is display-only.
  const matches = c => normalizeNavigationId(c.id) === id
    && normalizeNavigationId(c.student_id) === studentId
    && (c.subject === subject || c.subject == null);
  const course = id && studentId && (courses.value.find(matches) ?? allCoursesUnfiltered.value.find(matches));
  return {
    studentName: course?.student_name || '',
    subjectLabel: courseSubject({ subject, subject_name: course?.subject_name }),
  };
}
function getSubjectLabel(subject, form, courseId = form?.course_id) {
  return lessonDisplay(subject, form, courseId).subjectLabel;
}
// #740 Step 2：classTypeLabel / dayLabel / dayOfWeekFromDate / getWeekLabel /
// parseHour / TIME_STEP_MINUTES / normalizeTimeTo30 / computeEndTime
// 已剝離至 ../lib/calendarFormat.js（純函式 + 單元測試 calendarFormat.test.js）。

// 取得「下一個星期一」作為首堂日預設（若今天已過則下週一）
const getDefaultFirstClassDate = () => {
  const d = new Date();
  const day = d.getDay();
  const diff = day === 0 ? 1 : day === 1 ? 0 : 8 - day;
  d.setDate(d.getDate() + diff);
  return formatLocalDate(d);
};

// 計算當週各天的真實日期 (用於顯示與合併)，支援上週/下週偏移
const getDisplayDateFull = (dayOfWeek) => {
  const weekNum = displayWeek.value || 1;
  const year = displayYear.value;
  const month = displayMonth.value;
  const refMonday = getMondayOfMonthWeek(year, month, weekNum);
  const actualMonday = addDays(refMonday, weekOffset.value * 7);
  return addDays(actualMonday, dayOfWeek - 1);
};

/**
 * 以「目前週檢視實際渲染的週一～週日」計算 ClassSession / schedules 抓取範圍（再向兩側各三週），
 * 避免僅依開頁月份或錯用之 Date month 索引導致週邊日期堂次載不到。
 */
function getCalendarDataFetchBoundsYmd() {
  const ymds = [];
  for (let dow = 1; dow <= 7; dow += 1) {
    const ymd = getDisplayDateFull(dow);
    if (ymd) ymds.push(String(ymd).slice(0, 10));
  }
  return resolveCalendarDataFetchBoundsYmd(ymds, {
    displayYear: displayYear.value,
    displayMonth: displayMonth.value,
  });
}

// 目前週檢視實際渲染的週一～週日日期範圍（YYYY-MM-DD），供視窗包含判斷用。
const getVisibleWeekRangeYmd = () => {
  const ymds = [];
  for (let dow = 1; dow <= 7; dow += 1) {
    const ymd = getDisplayDateFull(dow);
    if (ymd) ymds.push(String(ymd).slice(0, 10));
  }
  ymds.sort();
  return ymds.length ? { min: ymds[0], max: ymds[ymds.length - 1] } : null;
};

const {
  courses,
  allCoursesUnfiltered,
  exceptions,
  calendarLoading,
  calendarLoadProgress,
  calendarLoadError,
  sessionDatesByCourseId,
  allStudents,
  teachers,
  teachersLoaded,
  lastCalendarFetch,
  loadCourses,
  loadStudents: loadCalendarStudents,
  loadTeachers,
  reloadCalendarData: reloadCalendarDataCore,
} = useCalendarDataLoad({
  branchId: computed(() => props.branchId),
  userId: computed(() => props.userId),
  isTeacher,
  viewMode,
  getCalendarDataFetchBoundsYmd,
});

const {
  showLeaveModal, closeLeaveModal, leaveForm, leaveDisplay, openLeaveModal, submitLeave, onContextLeave,
  leaveImpactPreview, leavePreviewReady, leaveCascadePlanLoading, leavePreviewError, leaveSubmitError, leaveSubmitting, refreshLeaveCascadePreview,
  showExtraModal, closeExtraModal, extraForm, computedExtraEndTime, extraParentPaymentType,
  extraSessionCheck, extraSessionChecking, extraSessionCheckError, extraSessionReady, extraSubmitting, refreshExtraSessionCheck,
  onExtraFormStartTimeChange, onExtraFormTimeChange, openExtraLesson, submitExtraLesson,
} = useCalendarLeaveExtra({
  supabase,
  branchId: computed(() => props.branchId),
  userRole: computed(() => props.userRole),
  onLeaveCommitted: (form) => sentenceCommitted(form), onExtraCommitted: (form, saved) => sentenceCommitted(form, saved),
  onLeaveShiftSuccess: () => toastRef.value?.show?.({ title: '請假與續約順延已完成', variant: 'success', durationMs: 4000 }),
  showModal,
  modalForm,
  editingCourseId,
  contextMenu,
  loadCourses,
  getToken,
  allStudents,
  getSubjectLabel,
});

const {
  featureSubstituteV2,
  showSubstituteModal, substituteForm, substituteSubmitting, substituteDisplay,
  openSubstituteModal, openSubstituteFromDrag, submitSubstitute,
  showSubstituteV2Modal, substituteV2PickerRef, toastRef, substituteV2Context,
  substituteV2SessionId, substituteV2Submitting, branchNameMap,
  openSubstituteV2Modal, onSubstituteV2Submit, showTeacherLeaveBatchModal,
  openTeacherLeaveBatch, teacherLeavePrefill, onBatchSubstituteSubmitted,
} = useCalendarSubstitute({
  branchId: computed(() => props.branchId),
  branchName: computed(() => props.branchName),
  showModal,
  modalForm,
  editingCourseId,
  courses,
  loadCourses,
  teachers,
  sessionDatesByCourseId,
  allStudents,
  getSubjectLabel,
  onCommitted: (form, saved) => sentenceCommitted(form, saved),
  reviewExisting: (...args) => reviewExisting(...args),
});

const {
  showRescheduleModal, rescheduleForm, rescheduleDisplay, computedRescheduleNewEnd,
  reschedulePreview, rescheduleSubmitting, rescheduleError,
  onRescheduleNewStartChange, beginReschedule, openRescheduleModal, submitReschedule: submitRescheduleCore,
} = useCalendarReschedule({
  supabase,
  branchId: computed(() => props.branchId),
  showModal,
  modalForm,
  editingCourseId,
  loadCourses,
  getToken,
  allStudents,
  courses,
  sessionDatesByCourseId,
  exceptions,
  getSubjectLabel,
  lessonDisplay,
  onCommitted: (form) => sentenceCommitted(form),
});

// A clicked cell carries its own occurrence. Never infer a substitute target from a neighbouring time.
function openLessonChange() {
  if (isTeacher.value) return;
  openRescheduleModal();
  if (!featureSubstituteV2) return;
  const list = sessionDatesByCourseId.value[String(editingCourseId.value)] || [];
  const source = resolveClickedSessionRow(list, historySessionId.value, modalForm.value.action_date, modalForm.value.start_time, openedFromCell.value);
  rescheduleForm.value = calendarLessonForm(rescheduleForm.value, modalForm.value, source, rescheduleDisplay.value.studentName);
}
const editingLesson = computed(() => !!(showRescheduleModal.value && rescheduleForm.value.lesson_change && !isTeacher.value));
const reviewExisting = useExistingLessonReview(() => [
  props.branchId, props.userRole, showRescheduleModal.value, rescheduleForm.value,
  rescheduleForm.value?.session_id, rescheduleForm.value?.student_id,
  showSubstituteModal.value, substituteForm.value, substituteForm.value.substitute_teacher_id,
  showSubstituteV2Modal.value, substituteV2Context.value, substituteV2SessionId.value,
], (nav) => emit('navigate', nav));
const lessonEdit = useLessonChange({
  form: rescheduleForm, open: editingLesson, teachers, branchId: computed(() => props.branchId),
  fetchBatch: fetchTeachersAvailability, submitTeacher: onSubstituteV2Submit,
  submitTime: submitReschedule, close: () => { showRescheduleModal.value = false; },
});

// #6468: when the new slot is taken, propose which other lesson to move.
const { visible: chainVisible, choosing: chainChoosing, submitting: chainSubmitting, panel: chainPanel, on: chainOn } = useRescheduleChain({
  branchId: computed(() => props.branchId), show: computed(() => showRescheduleModal.value && (!editingLesson.value || (lessonEdit.keep && !lessonEdit.uncertain))), form: rescheduleForm, preview: reschedulePreview, error: rescheduleError, getToken,
  onCommitted: (form) => sentenceCommitted(form),
  onApplied: async () => { showRescheduleModal.value = false; await loadCourses(); toastRef.value?.show?.({ title: '兩堂都調好了，之後每週照舊', variant: 'success', durationMs: 4000 }); },
});

const coursePreviewsBlocked = computed(() =>
  showModal.value || showLeaveModal.value || showExtraModal.value || showRescheduleModal.value
  || showSubstituteModal.value || showSubstituteV2Modal.value || showTeacherLeaveBatchModal.value
  || historyOpen.value || Boolean(draggingCourse.value) || contextMenu.value.show,
);

async function submitReschedule(onUnknown) {
  if (!showRescheduleModal.value || rescheduleSubmitting.value) return;
  const workflowStep = 'reschedule';
  const submitted = rescheduleForm.value;
  const active = () => submitted === rescheduleForm.value && calendarWorkflowStarts.has(workflowStep);
  if (!calendarWorkflowStarts.has(workflowStep)) startCalendarWorkflow(workflowStep);
  try {
    const committed = await submitRescheduleCore(onUnknown);
    if (!active()) return;
    if (rescheduleError.value) {
      calendarWorkflowError(workflowStep, 'validation');
    } else if (committed === true) {
      finishCalendarWorkflow(workflowStep);
      void trackWorkflowEvent('calendar', 'returned', props.branchId, { step: workflowStep, target: 'calendar' });
    } else {
      calendarWorkflowStarts.delete(workflowStep);
    }
  } catch (error) {
    if (active()) calendarWorkflowError(workflowStep, error);
  }
}

// 日檢視以天為單位、週檢視以週為單位切換
const stepDate = (dir) => {
  if (isWeekOverview.value) { weekOffset.value += dir; return; }
  jumpToDateWeek(addDays(selectedDateStr.value, dir));
};

const jumpToDateWeek = (dateValue = jumpToDate.value) => {
  const ymd = String(dateValue || '').slice(0, 10);
  if (!ymd) return;
  jumpToDate.value = ymd;
  const target = new Date(ymd + 'T12:00:00');
  if (Number.isNaN(target.getTime())) return;

  displayYear.value = target.getFullYear();
  displayMonth.value = target.getMonth() + 1;
  displayWeek.value = getWeekNumberOfDate(ymd);
  weekOffset.value = 0;
  const dow = target.getDay();
  selectedDayIdx.value = dow === 0 ? 6 : dow - 1;
};

const focusCalendarToday = () => {
  const today = new Date();
  const ymd = formatLocalDate(today);
  displayYear.value = today.getFullYear();
  displayMonth.value = today.getMonth() + 1;
  displayWeek.value = getWeekNumberOfDate(ymd);
  weekOffset.value = 0;
  selectedDayIdx.value = today.getDay() === 0 ? 6 : today.getDay() - 1;
  jumpToDate.value = ymd;
  isWeekOverview.value = isTeacher.value;
};



const getDisplayDateString = (dayOfWeek) => {
  const full = getDisplayDateFull(dayOfWeek);
  if (!full) return '';
  const [, m, d] = full.split('-');
  return `${parseInt(m)}/${parseInt(d)}`;
};

const isDateToday = (dayOfWeek) => {
  const full = getDisplayDateFull(dayOfWeek);
  if (!full) return false;
  return full === formatLocalDate(new Date());
};

const getCourseAriaLabel = (course, dateStr, compact, showTeacher = false) => {
  if (!course) return '課程';
  const name = course.student_name || '學生';
  const sub = courseSubject(course) || '課程';
  const time = course.start_time ? `${course.start_time}` : '';
  const date = dateStr ? `${dateStr} ` : '';
  const visibleLabels = [
    showTeacher && course.teacher_name, name, sub, courseCardTypeLabel(course.class_type, compact),
    rollCallBadge(course, dateStr)?.label, evalBadge(course, dateStr)?.label,
  ].filter(Boolean);
  return `${date}${time} ${visibleLabels.join(' ')}，點擊查看詳細資訊`;
};

const visibleWeekRangeLabel = computed(() => (
  formatCalendarRange(getDisplayDateFull(1), getDisplayDateFull(7))
));
// 日檢視顯示「當天＋當天堂數」，週檢視／老師清單維持整週範圍
const isDayScope = computed(() => viewMode.value === 'week' && !isWeekOverview.value);
const headerRangeLabel = computed(() => (
  isDayScope.value ? formatCalendarRange(selectedDateStr.value, selectedDateStr.value) : visibleWeekRangeLabel.value
));
const headerCourseCount = computed(() => (
  isDayScope.value ? getDayCourseCount(selectedDow.value) : weekCourseCount.value
));
const currentCalendarViewLabel = computed(() => calendarViewLabel({
  viewMode: viewMode.value,
  isWeekOverview: isWeekOverview.value,
}));

/**
 * 每門課的最後一堂日期，使用共用工具計算（與課程管理一致）。null 代表無限制（月結課程）。
 */
const courseLastSessionDate = computed(() => {
  const result = {};
  courses.value.forEach(c => {
    const cid = c.id != null ? String(c.id) : '';
    const dateSet = sessionDatesSetByCourseId.value[cid];
    if (dateSet && dateSet.size) {
      result[cid] = Array.from(dateSet).sort().pop();
      return;
    }
    result[cid] = null;
  });
  return result;
});

/** 每門課的「實際上課日」集合（僅此 N 堂會顯示）：使用共用工具確保與課程管理一致 */
const sessionDatesSetByCourseId = computed(() => {
  const out = {};
  courses.value.forEach((c) => {
    const cid = c.id != null ? String(c.id) : '';
    const rows = sessionDatesByCourseId.value[cid];
    if (!Array.isArray(rows) || rows.length === 0) return;
    const dates = rows
      .filter((row) => String(row?.status || '').toLowerCase() !== 'cancelled')
      .map((row) => String(row?.session_date || '').slice(0, 10))
      .filter(Boolean);
    const dateSet = new Set(dates);
    if (dateSet && dateSet.size) out[cid] = dateSet;
  });
  return out;
});

/** 堂數制：targetDate 是否在該課程的「實際上課日」清單內（有 API 資料時用此判斷，保證與課程管理一致） */
function isDateInSessionList(courseId, targetDate) {
  const key = courseId != null ? String(courseId) : '';
  const set = sessionDatesSetByCourseId.value[key];
  if (!set || !set.size) return null; // 無 API 資料，交給呼叫方用 fallback
  return set.has(String(targetDate).slice(0, 10));
}

/** 堂數制課程的「恰好 N 堂」日期 Set；優先使用 cache，否則呼叫共用工具計算 */
function getSessionDateSetForCourse(c) {
  if (!c) return null;
  const cid = c.id != null ? String(c.id) : '';
  const cached = sessionDatesSetByCourseId.value[cid];
  if (cached && cached.size) return cached;
  return null;
}

/** 由開始／結束時間推算時長（小時，一位小數），供課表格與 ClassSession 一致 */
function durationHoursFromStartEnd(start, end) {
  if (!start || !end) return null;
  const toM = (t) => {
    const [h, m] = String(t).split(':').map(Number);
    return (h || 0) * 60 + (m || 0);
  };
  const diff = toM(end) - toM(start);
  if (diff <= 0) return null;
  return Math.round((diff / 60) * 10) / 10;
}

/**
 * 智慧排課格子用的時段：優先該日的 ClassSession（與點名一致），否則後端 day_time_slots 對應星期幾，
 * 最後才用課程主檔 start_time（後端目前取 day_time_slots[0]，多日不同時會錯）。
 */
function resolveCourseGridTimes(c, dow, targetYmd) {
  const all = resolveAllCourseGridTimesForDate(c, dow, targetYmd);
  return all[0];
}

/**
 * 回傳該日所有堂次的時段陣列（同日多時段場景回傳多筆，例如週六 13:00 + 17:00）。
 */
function resolveAllCourseGridTimesForDate(c, dow, targetYmd) {
  const ymd = String(targetYmd || '').slice(0, 10);
  const rowKey = String((c && c.is_exception) ? (c.student_course_id ?? c.id) : (c?.id ?? ''));
  const rows = sessionDatesByCourseId.value[rowKey];
  if (ymd && Array.isArray(rows) && rows.length) {
    const sameDate = rows.filter((r) => String(r.session_date || '').slice(0, 10) === ymd);
    if (sameDate.length > 0) {
      const hits = sameDate.filter((r) => String(r?.status || '').toLowerCase() !== 'cancelled');
      if (hits.length > 0) {
        return hits.map((hit) => {
          const st = normalizeTimeTo30(hit.start_time);
          const en = hit.end_time ? normalizeTimeTo30(hit.end_time) : computeEndTime(st, c.duration_hours || 2);
          const dh = (durationHoursFromStartEnd(st, en) ?? Number(c.duration_hours)) || 2;
          const teacherFields = hit.teacher_id != null
            ? { teacher_id: hit.teacher_id, teacher_name: hit.teacher_name || c.teacher_name }
            : {};
          return { ...teacherFields, start_time: st, end_time: en, duration_hours: dh };
        });
      }
      // 當日僅有已取消堂次時，不可回退契約時段，否則課表仍會出現區塊 +「取消」角標
      return [];
    }
  }
  const slots = Array.isArray(c.day_time_slots) ? c.day_time_slots : [];
  const matchingSlots = slots.filter((s) => Number(s.day) === Number(dow));
  if (matchingSlots.length > 0) {
    return matchingSlots.map((slot) => {
      const st = normalizeTimeTo30(slot.start_time);
      const dh = Number(slot.duration_hours) || Number(c.duration_hours) || 2;
      const en = computeEndTime(st, dh);
      return { start_time: st, end_time: en, duration_hours: dh };
    });
  }
  const defSt = normalizeTimeTo30(c.start_time || '');
  const defDh = Number(c.duration_hours) || 2;
  return [{
    start_time: defSt,
    end_time: (c.end_time && normalizeTimeTo30(c.end_time)) || computeEndTime(defSt || '08:00', defDh),
    duration_hours: defDh,
  }];
}

/** 堂數制是否超過購買堂數；與課程管理一致：只到最後一堂日，之後一律視為超過 */
function isOverSessionLimit(courseId, targetDate) {
  const course = courses.value.find((item) => String(item.id) === String(courseId));
  const paymentType = String(course?.payment_type || (course?.ScheduleMode === 'count' ? 'session' : 'monthly') || 'session');
  if (paymentType !== 'session') return false;
  const key = courseId != null ? String(courseId) : '';
  const endDate = courseLastSessionDate.value[key];
  if (endDate == null) return true;
  return String(targetDate).slice(0, 10) > endDate;
}


function rollCallSessionKey(course) {
  return String(course.is_exception ? (course.student_course_id ?? course.id) : course.id);
}

function findSessionRowForCell(course, ymd) {
  const key = rollCallSessionKey(course);
  const rows = sessionDatesByCourseId.value[key];
  if (!Array.isArray(rows) || !rows.length) return null;
  // #224: delegate to the same exact-time-then-any-same-date-fallback resolver
  // already used (and tested) by the substitute flow, so a materialized session
  // whose time deviates from the course's default start_time (e.g. #211 逐堂手動排課
  // with a user-chosen time) is still found here, not just in the grid-render path
  // (resolveAllCourseGridTimesForDate already has no such restriction).
  return resolveSessionRowForCell(rows, ymd, course.start_time);
}

// in-app #342: one wording for what happened to the lesson (lib/lessonStatusBadge.js).
function rollCallBadge(course, ymd) {
  return lessonStatusBadge(findSessionRowForCell(course, ymd));
}

const LEAVE_STATUSES = new Set(['leave', 'leave_adjusted', 'excused', 'cancelled']);

function evalBadge(course, ymd) {
  const row = findSessionRowForCell(course, ymd);
  if (!row) return null;
  const st = String(row.status || '').toLowerCase();
  if (LEAVE_STATUSES.has(st)) return null;
  const endTime = row.end_time || '23:59';
  const sessionEnd = new Date(`${row.session_date}T${endTime}`);
  if (sessionEnd >= new Date()) return null;
  if (row.learning_record_status === 'approved') return null;
  if (!row.learning_record_id || row.learning_record_status === 'missing' || !row.learning_record_body_filled) {
    return { kind: 'eval-missing', label: '評' };
  }
  return null;
}

// Get courses at a specific day + hour (start hour)
// 支援固定多日（如一四）：days_of_week 有值時在該幾天都顯示；堂數制：該格日期不得超過課程最後一堂日
const getCoursesAt = (dayOfWeek, hour) => {
  const dow = parseInt(dayOfWeek);
  const targetDate = getDisplayDateFull(dow);
  const targetYmd = targetDate ? String(targetDate).slice(0, 10) : '';
  return filteredCourses.value.filter(c => {
    const cStart = parseHour(c.start_time);
    if (cStart !== hour) return false;
    const days = (c.days_of_week && c.days_of_week.length) ? c.days_of_week : [parseInt(c.day_of_week) || 0];
    if (!days.includes(dow)) return false;
    if (targetYmd) {
      // Exception entries (rescheduled-to / extra) are explicitly placed on a date — never block them
      if (!c.is_exception) {
        const cid = String(c.student_course_id ?? c.id);
        const lastDate = courseLastSessionDate.value[cid];
        const paymentType = String(c.payment_type || (c.ScheduleMode === 'count' ? 'session' : 'monthly') || 'session');
        if (paymentType === 'session') {
          if (lastDate != null && targetYmd > lastDate) return false;
          const purchased = Math.max(0, parseInt(c.sessions_purchased ?? c.SessionCount ?? 0, 10) || 0);
          if (lastDate == null && purchased > 0) return false;
        }
      }
    }
    return true;
  });
};

const SLOT_HEIGHT = 56;
const SLOT_BORDER = 1;
const SLOT_TOTAL = SLOT_HEIGHT + SLOT_BORDER;
const getBlockHeight = (course) => {
  const dh = course.duration_hours || 1;
  return dh * SLOT_TOTAL - SLOT_BORDER - 6;
};

// Calculate style for course blocks to display side-by-side when overlapping
const getCourseBlockStyle = (course, dayOfWeek, hour, idx) => {
  const coursesAtSlot = getCoursesAt(dayOfWeek, hour);
  const total = coursesAtSlot.length;
  const gap = 2; // px gap between blocks

  if (total <= 1) {
    // Single course: full width
    return {
      ...getTeacherCardColors(course.teacher_id),
      height: getBlockHeight(course) + 'px',
      left: '2px',
      right: '2px'
    };
  }

  // Multiple courses: divide width equally
  const widthPercent = 100 / total;
  const leftPercent = idx * widthPercent;

  return {
    ...getTeacherCardColors(course.teacher_id),
    height: getBlockHeight(course) + 'px',
    left: `calc(${leftPercent}% + ${gap}px)`,
    width: `calc(${widthPercent}% - ${gap * 2}px)`,
    right: 'auto'
  };
};

const isSessionCancelledOnDate = (course, ymd) => {
  if (!ymd) return false;
  const key = String((course.is_exception ? (course.student_course_id ?? course.id) : course.id) ?? '');
  const rows = sessionDatesByCourseId.value[key];
  if (!Array.isArray(rows) || !rows.length) return false;
  const sameDate = rows.filter(r => String(r.session_date || '').slice(0, 10) === ymd);
  return sameDate.length > 0 && sameDate.every(r => String(r.status || '').toLowerCase() === 'cancelled');
};

// Returns true when the course on this date is on leave (請假 / 已請假).
// Two signals are consulted so the check works regardless of which source is
// already loaded in the current view:
//   1. ClassSession row status (sessionDatesByCourseId) — authoritative once loaded.
//   2. schedules exception (exceptions.value) with status='leave' — covers newly
//      created leave entries before the ClassSession list refreshes.
// Used by getSlotOccupancy so that a leave card keeps showing the 假 badge but
// frees up its seat in the capacity badge (e.g. 2/2 → 1/2) so another student
// can be booked into the same slot.
const isSessionOnLeaveOnDate = (course, ymd) => {
  if (!ymd) return false;
  const courseKey = String((course.is_exception ? (course.student_course_id ?? course.id) : course.id) ?? '');
  const rows = sessionDatesByCourseId.value[courseKey];
  if (Array.isArray(rows) && rows.length) {
    const sameDate = rows.filter(r => String(r.session_date || '').slice(0, 10) === ymd);
    // #3914: a date can hold two lessons of one course; this card's own lesson (same start time) decides.
    const cardStart = String(course.start_time || '').slice(0, 5);
    const ownLesson = cardStart ? sameDate.find(r => String(r.start_time || r.StartTime || '').slice(0, 5) === cardStart) : null;
    if (ownLesson) return LEAVE_STATUSES.has(String(ownLesson.status || '').toLowerCase());
    if (sameDate.length > 0) {
      const allLeave = sameDate.every(r => LEAVE_STATUSES.has(String(r.status || '').toLowerCase()));
      if (allLeave) return true;
    }
  }
  const leaveCourseId = course.is_exception ? (course.student_course_id ?? course.id) : course.id;
  if (leaveCourseId == null) return false;
  return hasLeaveExceptionForCourseDate(exceptions.value, toYmd(ymd), leaveCourseId, course.start_time);
};

const courseOccupiesHourOnDate = (course, ymd, hour) => {
  if (!ymd) return true;
  const courseKey = String((course.is_exception ? (course.student_course_id ?? course.id) : course.id) ?? '');
  const rows = sessionDatesByCourseId.value[courseKey];
  const sameDate = Array.isArray(rows)
    ? rows.filter((r) => String(r.session_date || r.SessionDate || r.date || '').slice(0, 10) === ymd)
    : [];
  return weeklyTemplateOccupiesHour({ sessionRowsOnDate: sameDate, hour, parseHour });
};

// 同一位老師掛兩個帳號、顯示名稱相同時，dayViewTeacherColumns/visibleTeachers 只會合併顯示一欄
// （代表 ID 為課程數較多的那個帳號），但課程本身的 teacher_id 仍是原本各自的帳號 ID。
// 這裡務必比對「別名帳號集合」而非單一 teacherId，否則掛在另一個別名帳號下的課程會直接消失
// （in-app #219/#223 根因：吳宥萱試聽掛在「高為澎」的第二個帳號，欄位被合併後課程再也比對不到）。
const getTeacherAliasIdSet = (teacherId) => {
  const entry = visibleTeachers.value.find((t) => String(t.id) === String(teacherId));
  return new Set(resolveTeacherAliasIds(entry, teacherId));
};

const getCoursesForTeacherAt = (teacherId, hour) => getCoursesForAliasSetAt(getTeacherAliasIdSet(teacherId), hour);

const getCoursesForAliasSetAt = (aliasSet, hour) => {
  return filteredCourses.value.filter(c => {
    if (!courseBelongsToTeacherAlias(c, aliasSet)) return false;
    if (parseHour(c.start_time) !== hour) return false;
    if (c.day_of_week !== selectedDow.value) return false;
    if (!courseMatchesStudentSearch(c)) return false;
    if (isSessionCancelledOnDate(c, selectedDateStr.value)) return false;
    if (!courseOccupiesHourOnDate(c, selectedDateStr.value, hour)) return false;
    return true;
  }).map((c) => (
    c.class_session_id != null
      ? c
      : { ...c, class_session_id: exactSessionIdForCell(sessionDatesByCourseId.value[rollCallSessionKey(c)], selectedDateStr.value, c.start_time) }
  ));
};

const getTeacherCourseBlockStyle = (course, teacherId, hour, idx) => {
  const coursesAtSlot = getCoursesForTeacherAt(teacherId, hour);
  const total = coursesAtSlot.length + holdsForTeacherAt(teacherId, hour).length;
  const gap = 2;
  if (total <= 1) {
    return {
      ...getTeacherCardColors(course.teacher_id),
      height: getBlockHeight(course) + 'px',
      left: '2px',
      right: '2px'
    };
  }
  const widthPercent = 100 / total;
  return {
    ...getTeacherCardColors(course.teacher_id),
    height: getBlockHeight(course) + 'px',
    left: `calc(${idx * widthPercent}% + ${gap}px)`,
    width: `calc(${widthPercent}% - ${gap * 2}px)`,
    right: 'auto'
  };
};

const getDayCourseCount = (dow) => {
  const ymd = getDisplayDateFull(dow);
  return filteredCourses.value.filter(c =>
    c.day_of_week === dow &&
    courseMatchesStudentSearch(c) &&
    !isSessionCancelledOnDate(c, ymd)
  ).length;
};

// #740 Step 4b：DayTabsBar 的資料來源（父層 Container 計算，子層純渲染）
const dayTabs = computed(() => dayNames.map((name, idx) => ({
  name,
  dateLabel: getDisplayDateString(idx + 1),
  count: getDayCourseCount(idx + 1),
  isToday: isDateToday(idx + 1),
})));

// Week Overview helpers
const getCoursesForWeekCell = (dow, hour) => {
  return filteredCourses.value.filter(c => {
    if (weekViewTeacherIds.value.length > 0 && !weekViewExpandedTeacherIdSet.value.has(String(c.teacher_id))) return false;
    if (c.day_of_week !== dow) return false;
    if (parseHour(c.start_time) !== hour) return false;
    if (!courseMatchesStudentSearch(c)) return false;
    if (isSessionCancelledOnDate(c, getDisplayDateFull(dow))) return false;
    return true;
  });
};

// 試聽暫留 (in-app #575): directors see and manage holds; the server clash check is the authority.
const canHoldTrials = computed(() => !isTeacher.value && isDirectorRole(props.userRole) && Number(props.branchId || 0) > 0);
const trialHolds = ref([]);
const holdToken = ref('');
const showHoldDialog = ref(false);
const holdPrefill = ref({});
// The dialog's open flag is separate from the hold it shows: AlertDialogAction closes the dialog in the same click as
// confirm, so confirm must not depend on the dialog still being open.
const holdToCancel = ref(null);
const holdCancelOpen = ref(false);
const openHoldCancel = (hold) => { holdToCancel.value = hold; holdCancelOpen.value = true; };
const holdCancelling = ref(false);
const ymdOfDow = (dow) => String(getDisplayDateFull(dow) || '').slice(0, 10);
const loadTrialHolds = async () => {
  if (!canHoldTrials.value) { trialHolds.value = []; return; }
  // ponytail: a failed read only hides the cards; the server still refuses a clash with an existing hold.
  try {
    holdToken.value = (await getToken()) || '';
    trialHolds.value = await getTrialHolds(holdToken.value, ymdOfDow(1), ymdOfDow(7));
  } catch { trialHolds.value = []; }
};
const holdsForWeekCell = (dow, hour) => holdsInSlot(trialHolds.value, {
  date: ymdOfDow(dow), hour, campusId: props.branchId,
  teacherIds: weekViewTeacherIds.value.length > 0 ? weekViewExpandedTeacherIdSet.value : null,
});
const holdsForTeacherAt = (teacherId, hour) => holdsInSlot(trialHolds.value, {
  date: ymdOfDow(selectedDow.value), hour, campusId: props.branchId, teacherIds: getTeacherAliasIdSet(teacherId),
});
const holdWeekStyle = (hold, dow, hour, hIdx) => {
  const lessons = getCoursesForWeekCell(dow, hour).length;
  return { ...holdBlockStyle(hold), ...laneStyle(lessons + hIdx, lessons + holdsForWeekCell(dow, hour).length) };
};
const holdDayStyle = (hold, teacherId, hour, hIdx) => {
  const lessons = getCoursesForTeacherAt(teacherId, hour).length;
  return { ...holdBlockStyle(hold), ...laneStyle(lessons + hIdx, lessons + holdsForTeacherAt(teacherId, hour).length) };
};
const openHoldDialog = async (prefill = {}) => {
  holdToken.value = (await getToken().catch(() => null)) || holdToken.value;
  holdPrefill.value = prefill;
  showHoldDialog.value = true;
};
const onHoldCreated = async () => {
  toastRef.value?.show?.({ title: '已暫留這個時段', variant: 'success', durationMs: 3000 });
  await loadTrialHolds();
};
const confirmCancelHold = async () => {
  const hold = holdToCancel.value;
  if (!hold) return;
  holdCancelling.value = true;
  try {
    await cancelTrialHold(holdToken.value, hold.id);
    toastRef.value?.show?.({ title: '已取消暫留，時段空出來了', variant: 'success', durationMs: 3000 });
    await loadTrialHolds();
  } catch (e) {
    toastRef.value?.show?.({ title: e?.message || '沒有取消成功，請再試一次。', variant: 'error', durationMs: 5000 });
  } finally {
    holdCancelling.value = false;
    holdCancelOpen.value = false;
  }
};
watch([() => props.branchId, () => props.userRole, displayYear, displayMonth, displayWeek, weekOffset], loadTrialHolds, { immediate: true });

const getWeekTeacherDayCount = (dow) => {
  return filteredCourses.value.filter(c => {
    if (weekViewTeacherIds.value.length > 0 && !weekViewExpandedTeacherIdSet.value.has(String(c.teacher_id))) return false;
    return c.day_of_week === dow && courseMatchesStudentSearch(c);
  }).length;
};

const getWeekCourseBlockStyle = (course, dow, hour, idx) => {
  const coursesAtSlot = getCoursesForWeekCell(dow, hour);
  const total = coursesAtSlot.length + holdsForWeekCell(dow, hour).length;
  const gap = 2;
  if (total <= 1) {
    return {
      ...getTeacherCardColors(course.teacher_id),
      height: getBlockHeight(course) + 'px',
      left: '2px',
      right: '2px'
    };
  }
  const widthPercent = 100 / total;
  return {
    ...getTeacherCardColors(course.teacher_id),
    height: getBlockHeight(course) + 'px',
    left: `calc(${idx * widthPercent}% + ${gap}px)`,
    width: `calc(${widthPercent}% - ${gap * 2}px)`,
    right: 'auto'
  };
};

// Combine active profiles with any teachers currently assigned to courses
const filterTeacherOptions = computed(() => {
  const map = new Map();
  // Add active teachers first. in-app #624: a deactivated (離職) teacher keeps a column only while they
  // still hold a course or a (substitute) lesson in the loaded week, so those lessons stay handleable.
  // A 試聽暫留 counts too: the hold button lives in the teacher's column, so without it the hold could not be cancelled.
  const busyIds = new Set([...courses.value, ...filteredCourses.value, ...trialHolds.value].map(c => Number(c.teacher_id || 0)));
  teachers.value
    .filter(t => isAssignableTeacher(t) || busyIds.has(Number(t.id)))
    .forEach(t => map.set(t.id, t.username));
  // Add any teachers found in courses
  courses.value.forEach(c => {
    if (c.teacher_id && c.teacher_name && c.teacher_name !== '未指派' && !map.has(c.teacher_id)) {
      map.set(c.teacher_id, c.teacher_name);
    }
  });
  // Merge duplicate display names (same human teacher with multiple accounts),
  // and prefer the account currently carrying actual courses in calendar.
  const byName = new Map();
  Array.from(map.entries()).forEach(([id, username]) => {
    const name = String(username || '').trim();
    const tid = Number(id);
    if (!name || !Number.isFinite(tid) || tid <= 0) return;
    if (!byName.has(name)) byName.set(name, []);
    byName.get(name).push(tid);
  });

  return Array.from(byName.entries()).map(([username, ids]) => {
    const scored = ids
      .map((id) => ({
        id,
        courseCount: courses.value.filter((c) => Number(c.teacher_id || 0) === id).length,
      }))
      .sort((a, b) => {
        if (a.courseCount !== b.courseCount) return b.courseCount - a.courseCount;
        return a.id - b.id;
      });
    return {
      id: scored[0]?.id || ids[0],
      username,
      alias_ids: ids,
    };
  });
});

// A same-name teacher alias must never expand a teacher's own room list.
const roomCourses = computed(() => {
  const inScope = c => !isTeacher.value || String(c.teacher_id) === currentTeacherId.value;
  const assigned = courses.value.filter(inScope);
  // A substitute has access to the merged occurrence, not all of the contract teacher's rooms.
  const contracts = new Map(courses.value.map(c => [String(c.id), c]));
  for (const occurrence of filteredCourses.value) {
    if (!inScope(occurrence) || occurrence.student_course_id == null) continue;
    const base = contracts.get(String(occurrence.student_course_id));
    if (!base || String(base.teacher_id) === String(occurrence.teacher_id)) continue;
    assigned.push({
      teacher_id: occurrence.teacher_id, teacher_name: occurrence.teacher_name,
      room_id: courseRoomKey(base), room_name: base.room_name,
    });
  }
  return assigned;
});
const roomDirectory = computed(() => calendarRoomDirectory(roomCourses.value, roomList.value, pickerRoomList.value));
const allRoomOptions = computed(() => roomDirectory.value.options);
const roomLabels = computed(() => roomNames(allRoomOptions.value));
function teacherRooms(assigned) {
  const roomIds = [...new Set(assigned.map(courseRoomKey).filter(Boolean))];
  return { roomIds, roomLabel: roomCaption(roomIds, roomLabels.value) };
}

const visibleTeachers = computed(() => {
  const teacherList = filterTeacherOptions.value.map(t => {
    const aliasSet = new Set((t.alias_ids || [t.id]).map((id) => Number(id)));
    const teacherCourses = roomCourses.value.filter(c => aliasSet.has(Number(c.teacher_id || 0)));
    return { ...t, ...teacherRooms(teacherCourses) };
  });
  let filtered = teacherList;
  if (roomFilter.value) {
    filtered = filtered.filter(t => t.roomIds.includes(roomFilter.value));
  }
  if (teacherSearch.value) {
    const q = teacherSearch.value.toLowerCase();
    filtered = filtered.filter(t => t.username.toLowerCase().includes(q));
  }
  if (studentSearch.value.trim()) {
    const dowFilter = !isWeekOverview.value ? selectedDow.value : null;
    const tidSet = new Set(
      filteredCourses.value
        .filter((c) => {
          if (!courseMatchesStudentSearch(c)) return false;
          if (dowFilter != null && c.day_of_week !== dowFilter) return false;
          return true;
        })
        .map((c) => String(c.teacher_id))
    );
    filtered = filtered.filter((t) => {
      const aliases = Array.isArray(t.alias_ids) && t.alias_ids.length > 0 ? t.alias_ids : [t.id];
      return aliases.some((id) => tidSet.has(String(id)));
    });
  }
  if (filterTeacherId.value) {
    const tid = String(filterTeacherId.value);
    filtered = filtered.filter(t => String(t.id) === tid);
  }
  if (isTeacher.value && currentTeacherId.value) {
    filtered = filtered.filter(t => String(t.id) === currentTeacherId.value);
    // Defensive fallback: if options are stale, still render from current courses.
    if (filtered.length === 0) {
      const mine = roomCourses.value.find(c => String(c.teacher_id) === currentTeacherId.value);
      if (mine) {
        filtered = [{
          id: mine.teacher_id,
          username: mine.teacher_name || '我的課表',
          ...teacherRooms(roomCourses.value),
        }];
      }
    }
  }
  // 日檢視：當日有排課的老師優先置左，無課老師排後方，減少橫向捲動
  const dowForSort = !isWeekOverview.value ? selectedDow.value : null;
  // In-app #364: "has course" must match what the day grid can render, otherwise a
  // course outside 08–22 (or not occupying any grid hour) leaves an empty column.
  const teacherHasCourseToday = (aliasIds) => {
    if (dowForSort == null) return false;
    const aliasSet = new Set(aliasIds);
    // A teacher holding only a 試聽暫留 keeps the column, so the hold stays visible and cancellable.
    return hours.some((h) => getCoursesForAliasSetAt(aliasSet, h).length > 0
      || holdsInSlot(trialHolds.value, { date: ymdOfDow(dowForSort), hour: h, campusId: props.branchId, teacherIds: aliasSet }).length > 0);
  };
  const withBusyFlag = filtered.map((t) => ({
    ...t,
    _hasCourseToday: teacherHasCourseToday(resolveTeacherAliasIds(t, t.id)),
  }));
  if (hideEmptyTeacherColumns.value && !isWeekOverview.value) {
    return withBusyFlag
      .filter((t) => t._hasCourseToday)
      .sort((a, b) => {
        if (a.roomLabel !== b.roomLabel) return a.roomLabel.localeCompare(b.roomLabel);
        return a.username.localeCompare(b.username);
      });
  }
  return withBusyFlag.sort((a, b) => {
    const ap = a._hasCourseToday ? 0 : 1;
    const bp = b._hasCourseToday ? 0 : 1;
    if (ap !== bp) return ap - bp;
    if (a.roomLabel !== b.roomLabel) return a.roomLabel.localeCompare(b.roomLabel);
    return a.username.localeCompare(b.username);
  });
});

// #740 Step 4c：WeekTeacherChips 資料源（color 由父層預算，active 時套用）
const teacherChips = computed(() => {
  const disabledIds = new Set(teachers.value.filter(t => !isAssignableTeacher(t)).map(t => Number(t.id)));
  return visibleTeachers.value
    .filter(t => resolveTeacherAliasIds(t, t.id).some(id => !disabledIds.has(id)))
    .map(t => ({ id: t.id, username: t.username, color: getTeacherColor(t.id) }));
});
const selectedTeacherChipIds = computed(() => weekViewTeacherIds.value.map(String));
const calendarSecondaryControlsSummary = computed(() => {
  const activeFilters = [
    roomFilter.value,
    teacherSearch.value.trim(),
    studentSearch.value.trim(),
    filterTeacherId.value,
    weekViewTeacherIds.value.length > 0 ? 'teacher-selection' : '',
    !isWeekOverview.value && hideEmptyTeacherColumns.value ? 'hide-empty' : '',
  ].filter(Boolean).length;
  return activeFilters > 0 ? `已啟用 ${activeFilters} 項篩選` : '目前顯示全部老師';
});

const dayViewTeacherColumns = computed(() => {
  if (isWeekOverview.value) return visibleTeachers.value;
  if (weekViewTeacherIds.value.length === 0) return visibleTeachers.value;
  return visibleTeachers.value.filter(t =>
    weekViewTeacherIdSet.value.has(String(t.id))
  );
});

async function loadCrossCampusBusySlots() {
  const requestId = ++crossCampusAvailabilityRequest;
  crossCampusBusyByTeacher.value = {};
  if (isTeacher.value || !Number(props.branchId) || !selectedDateStr.value || isWeekOverview.value) return;

  const date = selectedDateStr.value;
  const teacherIds = dayViewTeacherColumns.value
    .map((teacher) => Number(teacher.id))
    .filter((id) => id > 0);
  if (teacherIds.length === 0) return;

  // #5061: one batch request for every column instead of one per teacher.
  const byTeacher = await loadCrossCampusBusyByTeacher(teacherIds, date, props.branchId, fetchTeachersAvailability);
  if (requestId !== crossCampusAvailabilityRequest) return;
  crossCampusBusyByTeacher.value = byTeacher;
}

function isCrossCampusBusyAt(teacherId, hour) {
  return hasCrossCampusBusySlot(crossCampusBusyByTeacher.value[String(teacherId)] || [], hour);
}

function crossCampusBusyTitle(teacherId, hour) {
  return isCrossCampusBusyAt(teacherId, hour)
    ? '老師此時段在其他分校已有課程（僅提示，不會改變排課規則）'
    : undefined;
}

/** 週檢視目前選定老師名稱（多選時顯示聯集） */
const weekViewSelectedLabel = computed(() => {
  if (weekViewTeacherIds.value.length === 0) return '全部老師';
  const names = weekViewTeacherIds.value
    .map(id => visibleTeachers.value.find(t => String(t.id) === String(id))?.username)
    .filter(Boolean);
  if (names.length <= 3) return names.join('、');
  return names.slice(0, 2).join('、') + ` 等 ${names.length} 位`;
});

const isTeacherGridCompact = computed(() => visibleTeachers.value.length >= 10);
const gridTemplateStyle = computed(() => {
  const count = Math.max(1, visibleTeachers.value.length);
  const minColWidth = isTeacherGridCompact.value ? 140 : 150;
  return {
    gridTemplateColumns: `56px repeat(${count}, minmax(${minColWidth}px, 1fr))`,
  };
});

const displayWeekFilteredCourses = computed(() => {
  if (displayWeek.value === 0) return courses.value;
  // Legacy course patterns have five slots. A sixth calendar week uses the same
  // filter as reaching it via the next-week arrow from week five.
  const patternWeek = Math.min(displayWeek.value, 5);
  return courses.value.filter(c => {
    const wks = c.weeks || [1, 2, 3, 4, 5];
    return wks.includes(patternWeek);
  });
});

const resolveStudentName = (sid) => {
  if (!sid) return null;
  const fromCourse = courses.value.find(c => c.student_id === sid);
  if (fromCourse?.student_name && fromCourse.student_name !== '—') return fromCourse.student_name;
  const fromList = allStudents.value.find(s => s.id === sid);
  return fromList?.name || null;
};
const resolveTeacherName = (tid) => {
  if (!tid) return null;
  const fromCourse = courses.value.find(c => c.teacher_id === tid);
  if (fromCourse?.teacher_name && fromCourse.teacher_name !== '未指派') return fromCourse.teacher_name;
  const fromList = teachers.value.find(t => t.id === tid);
  return fromList?.username || null;
};

const filteredCourses = computed(() => {
  let list = displayWeekFilteredCourses.value;
  const teacherScopeId = isTeacher.value && currentTeacherId.value ? String(currentTeacherId.value) : '';
  // 週檢視：不可在合併 schedules 前先依 course.teacher_id 過濾——代課-only 契約仍為正班 TeacherID，
  // 合併後例外列才會帶代課老師的 teacher_id。非週檢視維持原過濾。
  if (teacherScopeId && viewMode.value !== 'week') {
    list = list.filter((c) => String(c.teacher_id) === teacherScopeId);
  }
  if (filterTeacherId.value && viewMode.value !== 'week') {
    const selectedTeacherId = String(filterTeacherId.value);
    list = list.filter(c => String(c.teacher_id ?? '') === selectedTeacherId);
  }
  
  // Merge exceptions based on the exact date of the current week view
  if (viewMode.value === 'week') {
    const weekDatesByDow = {};
    for (let dow = 1; dow <= 7; dow += 1) {
      weekDatesByDow[dow] = getDisplayDateFull(dow);
    }

    return mergeWeekCalendarOccurrences({
      courses: list,
      allCourses: allCoursesUnfiltered.value,
      exceptions: exceptions.value,
      sessionDatesByCourseId: sessionDatesByCourseId.value,
      weekDatesByDow,
      courseLastSessionDate: courseLastSessionDate.value,
      resolveAllCourseGridTimesForDate,
      isOverSessionLimit,
      normalizeTime: normalizeTimeTo30,
      computeEndTime,
      resolveStudentName,
      resolveTeacherName,
      filterTeacherId: filterTeacherId.value,
      teacherScopeId,
      isTeacher: isTeacher.value,
      currentTeacherId: currentTeacherId.value,
    });
  }
  
  return list;
});

const weekCourseCount = computed(() => filteredCourses.value.filter(courseMatchesStudentSearch).length);


// Teacher-grouped view
const teacherGroups = computed(() => {
  const map = {};
  filteredCourses.value.forEach(c => {
    const tid = c.teacher_id || 'unassigned';
    const tname = c.teacher_name || '未指派';
    if (!map[tid]) {
      map[tid] = shallowReactive({ teacher_id: tid, teacher_name: tname, courses: [], open: true });
    }
    map[tid].courses.push(c);
  });
  // Sort courses within each group by day then time
  Object.values(map).forEach(g => {
    g.courses = dedupeCalendarRowsByStudentSlot(g.courses, normalizeTimeTo30);
    g.courses.sort((a, b) => (a.day_of_week - b.day_of_week) || (a.start_time || '').localeCompare(b.start_time || ''));
  });
  return Object.values(map).sort((a, b) => b.courses.length - a.courses.length);
});

// --- Room Loading & CRUD ---
const roomRows = json => Array.isArray(json) ? json : (Array.isArray(json?.data) ? json.data : []);
let roomRequestSeq = 0;
onUnmounted(() => { roomRequestSeq += 1; });
const loadRooms = async () => {
  const request = ++roomRequestSeq;
  const branch = props.branchId;
  const current = () => request === roomRequestSeq && branch === props.branchId;
  const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
  const token = session?.access_token || '';
  if (!token || (!isTeacher.value && !props.branchId)) return;
  try {
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const roomParams = props.branchId ? `branch_id=${props.branchId}` : '';
    const res = await trackedFetch(`${baseUrl}/v1/rooms?${roomParams}`, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' }
    });
    if (res.ok) {
      const json = await res.json();
      if (!current()) return;
      roomList.value = roomRows(json);
    }
    if (!current()) return;
    // #5874: never keep the previous campus's shared rooms; until (or unless) the new list arrives the picker uses roomList.
    pickerRoomList.value = [];
    if (props.branchId) {
      const shared = await trackedFetch(`${baseUrl}/v1/rooms?${roomParams}&shared=1`, {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' }
      });
      if (shared.ok) {
        const json = await shared.json();
        if (current()) pickerRoomList.value = roomRows(json);
      }
    }
  } catch (e) {
    // Keep UI usable even if room options fail to load.
  }
};

const saveRoom = async () => {
  const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
  const token = session?.access_token || '';
  if (!token) return;
  const baseUrl = import.meta.env.VITE_API_BASE || '/api';
  const payload = { name: roomForm.value.name, capacity: Number(roomForm.value.capacity) || 1, campus_id: Number(props.branchId) };
  try {
    if (editingRoomId.value) {
      await trackedFetch(`${baseUrl}/v1/rooms/${editingRoomId.value}`, {
        method: 'PUT', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
    } else {
      await trackedFetch(`${baseUrl}/v1/rooms`, {
        method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
    }
    editingRoomId.value = null;
    roomForm.value = { name: '', capacity: 1 };
    await loadRooms();
  } catch (e) {
    alert('儲存教室失敗：' + e.message);
  }
};

const editRoom = (room) => {
  editingRoomId.value = room.id;
  roomForm.value = { name: room.name, capacity: room.capacity };
};

const deleteRoom = async (room) => {
  if (!confirm(`確定刪除教室「${room.name}」？`)) return;
  const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
  const token = session?.access_token || '';
  const baseUrl = import.meta.env.VITE_API_BASE || '/api';
  try {
    await trackedFetch(`${baseUrl}/v1/rooms/${room.id}`, {
      method: 'DELETE', headers: { Authorization: `Bearer ${token}` }
    });
    await loadRooms();
  } catch (e) {
    alert('刪除教室失敗：' + e.message);
  }
};

const cancelRoomEdit = () => {
  editingRoomId.value = null;
  roomForm.value = { name: '', capacity: 1 };
};

// --- Room Capacity Helper ---
const getRoomUsageAt = (dow, hour) => {
  const totalCapacity = roomList.value.reduce((sum, r) => sum + (r.capacity || 1), 0);
  if (totalCapacity === 0) return { occupied: 0, totalCapacity: 0, isFull: false };
  const teachersAtSlot = new Set();
  filteredCourses.value.forEach(c => {
    if (c.day_of_week !== dow) return;
    const cStart = parseHour(c.start_time);
    const cEnd = cStart + (c.duration_hours || 1);
    if (hour >= cStart && hour < cEnd) {
      teachersAtSlot.add(c.teacher_id);
    }
  });
  return { occupied: teachersAtSlot.size, totalCapacity, isFull: teachersAtSlot.size >= totalCapacity };
};

const isSlotRoomFull = (dow, hour) => {
  if (roomList.value.length === 0) return false;
  return getRoomUsageAt(dow, hour).isFull;
};

// --- Conflict Detection ---
// Rules: remaining seats follow the class type being added; mixed 1v2+1v3 uses unique students (#1889).
const getSlotOccupancy = (teacherId, dow, hour) => {
  const aliasSet = getTeacherAliasIdSet(teacherId);
  const coursesAtSlot = filteredCourses.value.filter(c => {
    if (!courseBelongsToTeacherAlias(c, aliasSet)) return false;
    if (c.day_of_week !== dow) return false;
    if (parseHour(c.start_time) !== hour) return false;
    if (!courseMatchesStudentSearch(c)) return false;
    const ymd = viewMode.value === 'day' ? selectedDateStr.value : getDisplayDateFull(dow);
    if (isSessionCancelledOnDate(c, ymd)) return false;
    // 已請假的課程不占用容量徽章的名額 — 該時段仍可排新學生。
    // 課程方塊本身仍會顯示（帶「假」角標），只是不算進 count。
    if (isSessionOnLeaveOnDate(c, ymd)) return false;
    if (!courseOccupiesHourOnDate(c, ymd, hour)) return false;
    return true;
  });
  return { ...occupancyBadge({ courses: coursesAtSlot }), raw: coursesAtSlot.length, courses: coursesAtSlot };
};

const checkConflict = () => {
  if (!modalForm.value.teacher_id || !modalForm.value.day_of_week || !modalForm.value.start_time) {
    conflictWarning.value = '';
    return;
  }

  const tid = modalForm.value.teacher_id;
  const dow = modalForm.value.day_of_week;
  const startH = parseHour(modalForm.value.start_time);
  const dur = modalForm.value.duration_hours || 2;
  const endH = startH + dur;
  const tName = teachers.value.find(t => t.id === tid)?.username || '老師';

  const overlapping = courses.value.filter(c => {
    if (c.id === editingCourseId.value) return false;
    if (c.teacher_id !== tid || c.day_of_week !== dow) return false;
    const cStart = parseHour(c.start_time);
    const cEnd = cStart + (c.duration_hours || 1);
    return startH < cEnd && endH > cStart;
  });

  // Room capacity check: if all rooms full and this teacher doesn't already teach at this slot
  if (roomList.value.length > 0) {
    const usage = getRoomUsageAt(dow, startH);
    const teacherAlreadyAtSlot = overlapping.length > 0;
    if (usage.isFull && !teacherAlreadyAtSlot) {
      conflictWarning.value = `${dayLabel(dow)} ${modalForm.value.start_time} 所有教室已滿（${usage.occupied}/${usage.totalCapacity}），無法排課`;
      return;
    }
  }

  if (overlapping.length === 0) {
    conflictWarning.value = '';
    return;
  }

  const verdict = incomingClassConflict({
    incomingType: modalForm.value.class_type,
    incomingTrialTarget: modalForm.value.trial_target_class_type ?? null,
    overlappingCourses: overlapping,
  });
  if (verdict.blocked) {
    const names = overlapping.map(c => c.student_name).filter(Boolean).join('、');
    const typeLabel = classTypeLabel(modalForm.value.class_type);
    const who = names ? `（${names}）` : '';
    if (verdict.reason === 'one_on_one') {
      conflictWarning.value = `${tName} ${dayLabel(dow)} 本分校已有一對一課程${who}，無法再加課`;
    } else if (verdict.reason === 'absolute') {
      conflictWarning.value = `${tName} ${dayLabel(dow)} 本分校已有 ${verdict.unique} 位學生${who}，上限 ${TEACHER_SLOT_ABSOLUTE_MAX} 位`;
    } else {
      conflictWarning.value = `${tName} ${dayLabel(dow)} 本分校已有 ${verdict.unique} 位學生${who}，已達${typeLabel}上限（${verdict.newMax} 位）`;
    }
    return;
  }

  conflictWarning.value = '';
};

// 主表單：開始時間改為 30 分鐘步進並同步結束時間
const onMainFormStartTimeChange = () => {
  modalForm.value.start_time = normalizeTimeTo30(modalForm.value.start_time);
  modalForm.value.end_time = computeEndTime(modalForm.value.start_time, modalForm.value.duration_hours);
  checkConflict();
};
const onMainFormTimeChange = () => {
  modalForm.value.end_time = computeEndTime(modalForm.value.start_time, modalForm.value.duration_hours);
  checkConflict();
};

// 主表單預計結束時間（僅顯示用，實際寫入仍用 modalForm.end_time）
const computedMainEndTime = computed(() =>
  computeEndTime(modalForm.value.start_time, modalForm.value.duration_hours)
);

// 本堂費用顯示：
// - session mode（按堂計費）：Single Source of Truth = 合約 Rate（rate_per_30min），
//   不讀取可能落伍的 session_charge 衍生值，確保與排課設定一致。
// - hour mode（按時計費）：優先讀取 ClassSession.session_charge（實際時長計費結果）；
//   未設定則 fallback 為 Rate × 標準時長作為標準費。
const currentSessionChargeDisplay = computed(() => {
  const courseId = editingCourseId.value;
  const dateStr = editingActionDate.value;
  const start = modalForm.value?.start_time;
  if (!courseId || !dateStr) return null;

  const rateUnit = String(modalForm.value?.rate_unit || 'session').toLowerCase();
  const rate = Number(modalForm.value?.rate_per_30min ?? 0);
  const durationHours = Number(modalForm.value?.duration_hours ?? 0);

  if (rateUnit === 'session') {
    if (rate > 0) {
      return { value: Math.round(rate), isAdjusted: false };
    }
    return null;
  }

  // hour mode
  const sessions = (sessionDatesByCourseId.value && sessionDatesByCourseId.value[String(courseId)]) || [];
  let matched = null;
  if (Array.isArray(sessions)) {
    matched = sessions.find((s) => {
      if (String(s?.session_date || '').slice(0, 10) !== String(dateStr).slice(0, 10)) return false;
      if (start && s?.start_time && String(s.start_time).slice(0, 5) !== String(start).slice(0, 5)) return false;
      return true;
    });
  }

  if (matched && matched.session_charge != null) {
    return { value: Number(matched.session_charge), isAdjusted: true };
  }

  if (rate > 0 && durationHours > 0) {
    const standard = Math.round(rate * durationHours);
    return { value: standard, isAdjusted: false };
  }
  return null;
});

// in-app #382: a manual course starts with no lesson, so the calendar can't show it; schedule the first one there.
const TEACHER_MANUAL_HANDOFF_MESSAGE = '手動排課的第一堂需由主任在「課程查找」按「排課」排入，排好後就會出現在行事曆。';
const openManualSessionInCourseMgmt = (studentId, courseId) => emit('navigate', buildManualSessionNav(studentId, courseId));
// in-app #342: the calendar shows a week; the contract's full lesson list lives in course management (排課與堂次).
function openCalendarFeedback(event) {
  event.currentTarget.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { bubbles: true }));
}

function openAllLessonsInCourseMgmt() {
  const c = courses.value.find((item) => item.id === editingCourseId.value);
  if (!c) return;
  showModal.value = false;
  emit('navigate', buildCourseMgmtOpsNav(c, { intent: 'lessons' }));
}

const handleUniversalSchedulerSuccess = async (result) => {
  const workflowStep = 'create';
  if (!calendarWorkflowStarts.has(workflowStep)) startCalendarWorkflow(workflowStep);
  showModal.value = false;
  const manual = result?.scheduling_policy === 'manual_occurrence' && result.student_class_id;
  if (!manual || isTeacher.value) await loadCourses(); // a director leaves the page right away for a manual course
  finishCalendarWorkflow(workflowStep);
  void trackWorkflowEvent('calendar', 'returned', props.branchId, { step: workflowStep, target: manual && !isTeacher.value ? 'course-mgmt' : 'calendar' });
  if (manual && isTeacher.value) alert(TEACHER_MANUAL_HANDOFF_MESSAGE);
  else if (manual) openManualSessionInCourseMgmt(result.student_id, result.student_class_id);
};

const showDuplicateInterceptModal = ref(false);
const duplicateConflicts = ref([]);
const interceptOriginalPayload = ref(null);
const forceSubmitting = ref(false);

function handleSchedulerDuplicate(evt) {
  duplicateConflicts.value = normalizeDuplicateConflicts(evt?.conflicts);
  interceptOriginalPayload.value = evt?.originalPayload || null;
  showDuplicateInterceptModal.value = true;
}

function extraGoToPurchase() {
  const courseId = Number(editingCourseId.value || 0);
  closeExtraModal();
  emit('navigate', buildStudentsCommercialNav({ id: courseId, student_id: extraForm.value.student_id }, { intent: 'purchase' }));
}

function interceptGoToPurchase(conflict) {
  showDuplicateInterceptModal.value = false;
  emit('navigate', buildStudentsCommercialNav({ id: conflict.existing_course_id, student_id: interceptOriginalPayload.value?.student_id }, { intent: 'purchase' }));
}

async function forceCreateCourse(decision) {
  const payload = interceptOriginalPayload.value;
  if (!payload || payload.class_type === 'trial') {
    showDuplicateInterceptModal.value = false;
    return;
  }
  if (!calendarWorkflowStarts.has('create')) startCalendarWorkflow('create');
  forceSubmitting.value = true;
  try {
    const result = await createUniversalClassSchedule({ ...payload, ...buildForceOverrideFields(decision) });
    showDuplicateInterceptModal.value = false;
    interceptOriginalPayload.value = null;
    showModal.value = false;
    const created = Number(result?.created_confirmed_sessions ?? 0) + Number(result?.created_future_sessions ?? 0);
    alert(`已強制建立 ${created} 堂課`);
    // in-app #382: a forced manual course has no lesson either — same handoff as a normal manual create.
    const handoff = payload.scheduling_policy === 'manual_occurrence' && result?.student_class_id && !isTeacher.value;
    if (!handoff) await loadCourses();
    finishCalendarWorkflow('create', 'completed', { result: 'forced' });
    void trackWorkflowEvent('calendar', 'returned', props.branchId, { step: 'create', target: handoff ? 'course-mgmt' : 'calendar' });
    if (handoff) openManualSessionInCourseMgmt(result.student_id ?? payload.student_id, result.student_class_id);
    else if (payload.scheduling_policy === 'manual_occurrence' && isTeacher.value) alert(TEACHER_MANUAL_HANDOFF_MESSAGE);
  } catch (err) {
    alert(err?.message || '強制建立失敗，請稍後再試');
    calendarWorkflowError('create', err);
  } finally {
    forceSubmitting.value = false;
  }
}

// --- Modal Actions ---
const openQuickAdd = () => {
  if (!calendarWorkflowStarts.has('create')) startCalendarWorkflow('create');
  editingCourseId.value = null;
  conflictWarning.value = '';
  const start = '16:00';
  modalForm.value = {
    student_id: '', subject: 'Math', teacher_id: '', class_type: 'one_on_one',
    weeks: [1, 2, 3, 4, 5],
    day_of_week: 1, days_of_week: [1], start_time: start, end_time: computeEndTime(start, 2),
    duration_hours: 2, rate_per_30min: 500, sessions_purchased: 8, sessions_used: 0,
    settlement_day: null, monthly_sessions: 4,
    payment_type: 'session',
    first_class_date: getDefaultFirstClassDate(),
    action_date: ''
  };
  syncRatePer2hFromModel();
  editingActionDate.value = '';
  showModal.value = true;
};

const onSlotClick = (dayOfWeek, hour, fullDateStr, teacherId) => {
  editingCourseId.value = null;
  editingActionDate.value = '';
  editingException.value = null;
  conflictWarning.value = '';
  const start = `${String(hour).padStart(2, '0')}:00`;
  modalForm.value = {
    student_id: '', subject: 'Math', teacher_id: resolveCreateTeacherId(teacherId, schedulerTeachers.value, createTeacherSeedOptions()), class_type: 'one_on_one',
    weeks: [1, 2, 3, 4, 5],
    day_of_week: dayOfWeek, days_of_week: [dayOfWeek],
    start_time: start,
    end_time: computeEndTime(start, 2),
    duration_hours: 2, rate_per_30min: 500, sessions_purchased: 8, sessions_used: 0,
    settlement_day: null, monthly_sessions: 4,
    payment_type: 'session',
    first_class_date: fullDateStr || getDefaultFirstClassDate(),
    action_date: fullDateStr
  };
  syncRatePer2hFromModel();
  checkConflict();
  showModal.value = true;
};

// Never let the contract silently replace the student on a conflicting occurrence.
function canOpenLesson(course, date) {
  const key = rollCallSessionKey(course);
  const contract = courses.value.find(c => String(c.id) === key)
    ?? allCoursesUnfiltered.value.find(c => String(c.id) === key);
  const session = findSessionRowForCell(course, date);
  const students = [course.student_id, contract?.student_id, session?.student_id ?? session?.studentId]
    .map(normalizeNavigationId).filter(Boolean);
  if (new Set(students).size <= 1) return true;
  calendarToast.warning('這堂課與課程的學生資料不一致，請重新整理並核對課程。');
  return false;
}

const onCourseClick = (course, fullDateStr, fromCell = false) => {
  if (!canOpenLesson(course, fullDateStr)) return;
  const baseId = course.is_exception ? course.student_course_id : course.id;
  editingCourseId.value = baseId;
  editingActionDate.value = fullDateStr || '';
  editingException.value = course.is_exception ? course : null;
  exceptionDeleteError.value = '';
  // in-app #690: a calendar cell carries its own lesson id (calendarOccurrenceMerge); a cell without one has no lesson, and
  // nothing is guessed for it. Only an entry that is not a cell (the schedule sentence) finds its lesson by time.
  openedFromCell.value = fromCell === true;
  historySessionId.value = openedFromCell.value ? (course.class_session_id || null) : (findSessionRowForCell(course, fullDateStr)?.id ?? null);
  resetSessionRecovery();
  moveContract.value = makeMoveContract();
  conflictWarning.value = '';
  const start = normalizeTimeTo30(course.start_time || '16:00');
  const baseCourse = courses.value.find(c => c.id === baseId) || course;
  
  modalForm.value = {
    student_id: baseCourse.student_id || course.student_id,
    subject: baseCourse.subject || course.subject,
    teacher_id: baseCourse.teacher_id || course.teacher_id || '',
    // in-app #376: who teaches this occurrence (a substitute differs from the contract teacher above).
    occurrence_teacher_id: course.teacher_id || '',
    occurrence_start: course.start_time,
    occurrence_end: course.end_time,
    teaching_campus_id: baseCourse.teaching_campus_id,
    class_type: baseCourse.class_type || course.class_type,
    trial_target_class_type: baseCourse.trial_target_class_type ?? null,
    weeks: baseCourse.weeks || [1, 2, 3, 4, 5],
    day_of_week: course.day_of_week,
    days_of_week: (baseCourse.days_of_week && baseCourse.days_of_week.length)
      ? [...baseCourse.days_of_week]
      : (course.day_of_week != null ? [course.day_of_week] : [1]),
    start_time: start,
    end_time: computeEndTime(start, course.duration_hours || 2),
    duration_hours: course.duration_hours || 2,
    rate_per_30min: baseCourse.rate_per_30min || 500,
    rate_unit: baseCourse.rate_unit || 'session',
    payment_type: baseCourse.payment_type || 'session',
    remaining_sessions: baseCourse.remaining_sessions || 0,
    settlement_day: baseCourse.settlement_day ?? null,
    monthly_sessions: baseCourse.monthly_sessions ?? null,
    first_class_date: baseCourse.first_class_date || '', // 編輯時可選填
    action_date: fullDateStr // Pass exact date clicked to Leaves/Reschedules
  };
  syncRatePer2hFromModel();
  showModal.value = true;
  void loadSessionRecovery(historySessionId.value);
  void loadCourseEvalRecords(baseId);
};

const loadCourseEvalRecords = async (courseId) => {
  const request = ++latestEvalRecordsRequest;
  courseEvalRecords.value = [];
  evalRecordsStatus.value = 'loading';
  let records = [];
  let status = 'error';
  try {
    const token = await getToken();
    // The server cuts at today (end_date) and pages by per_page; `limit` was never read.
    const resp = await trackedFetch(`/api/v1/learning-records?student_class_id=${courseId}&end_date=${ymdInTaipei()}&per_page=100`, {
      headers: token ? { Authorization: `Bearer ${token}` } : {}
    });
    if (resp.status === 401 || resp.status === 403) {
      status = 'unavailable';
    } else if (resp.ok) {
      const json = await resp.json();
      const rows = json?.data ?? json;
      if (!Array.isArray(rows)) throw new Error('Invalid course evaluation response');
      records = toCalendarEvalRecords(rows);
      status = 'ready';
    }
  } catch {
    // A network or parse failure keeps the retryable error state.
  }
  if (request !== latestEvalRecordsRequest) return;
  courseEvalRecords.value = records;
  evalRecordsStatus.value = status;
};

const deleteException = async () => {
  const exc = editingException.value;
  if (!exc || deletingException.value) return;
  exceptionDeleteError.value = '';
  const originalId = exc.original_id;
  if (!originalId || exc.class_session_id) {
    exceptionDeleteError.value = '找不到這筆調課紀錄，請重新整理課表後再試。';
    return;
  }
  const label = exc.subject ? `${exc.student_name} ${courseSubject(exc)}` : '';
  const accepted = await askConfirm({ title: '刪除這筆調課？', message: label, confirmLabel: '刪除調課', danger: true });
  if (!accepted || !showModal.value || editingException.value !== exc || deletingException.value) return;

  let pairedId = exc.original_schedule_id;
  if (!pairedId && exc.student_course_id) {
    const stored = exceptions.value.find(row => String(row.id) === String(originalId));
    const originalDate = stored?.original_schedule_date?.slice(0, 10);
    const originalStart = stored?.original_start_time?.slice(0, 5);
    if (originalDate && originalStart) {
      const matches = exceptions.value.filter(row =>
        row.status === 'rescheduled' &&
        String(row.student_course_id) === String(exc.student_course_id) &&
        row.schedule_date?.slice(0, 10) === originalDate &&
        row.start_time?.slice(0, 5) === originalStart
      );
      if (matches.length === 1) pairedId = matches[0].id;
    }
  }
  const ids = new Set([originalId, pairedId].filter(Boolean).map(String));
  let destinationDeleted = false;
  let deleteError = '';
  deletingException.value = true;
  try {
    for (const id of ids) {
      const { error } = await supabase.from('schedules').delete().eq('id', id);
      if (error) throw new Error(error.message || '刪除失敗，請稍後再試。');
      destinationDeleted = true;
    }
  } catch (error) {
    deleteError = error?.message || '無法確認刪除結果，請重新整理課表後再試。';
  } finally {
    deletingException.value = false;
  }

  if (!destinationDeleted) {
    if (showModal.value && editingException.value === exc) exceptionDeleteError.value = deleteError;
    else calendarToast.error(deleteError);
    return;
  }
  if (editingException.value === exc) {
    editingException.value = null;
    showModal.value = false;
  }
  await loadCourses();
  if (deleteError || !pairedId) {
    calendarToast.warning(`調課已刪除，原排課紀錄未能確認。${deleteError || '請核對原時段。'}`);
  } else {
    calendarToast.success('已刪除此調課');
  }
};

// ===== Cancel makeup class (取消補課) =====

const editingExceptionIsExtra = computed(() => {
  const exc = editingException.value;
  if (!exc?.original_id) return false;
  const src = exceptions.value.find(e => e.id === exc.original_id);
  return src?.type === 'extra' && src?.status === 'scheduled';
});

const cancelMakeupClass = async () => {
  const exc = editingException.value;
  if (!exc?.original_id) return;
  const label = [exc.student_name, courseSubject(exc)].filter(Boolean).join(' ');
  if (!confirm(`確定取消此補課排程？${label ? `（${label}）` : ''}\n取消後仍可在歷史記錄查閱，堂數不退還。`)) return;

  const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
  const token = session?.access_token || '';
  const res = await trackedFetch(`/api/v1/schedules/${exc.original_id}/cancel-makeup`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
  });

  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    alert(data.error || '取消失敗，請稍後再試');
    return;
  }

  editingException.value = null;
  showModal.value = false;
  await loadCourses();
  alert('補課已取消');
};

// ===== Cancel single session (取消本堂) =====

const cancelState = ref({ show: false, loading: false });
const { recovery: sessionRecovery, reset: resetSessionRecovery, load: loadSessionRecovery, restore: restoreSessionById } = useSessionRecovery();

const cancelTargetSession = computed(() => {
  if (!editingCourseId.value) return null;
  const dateStr = editingActionDate.value || modalForm.value?.action_date || selectedDateStr.value;
  if (!dateStr) return null;
  const course = courses.value.find((c) => String(c.id) === String(editingCourseId.value));
  if (!course) return null;
  // in-app #690: the clicked lesson, never a second guess from the contract's default time.
  return resolveClickedSessionRow(sessionDatesByCourseId.value[rollCallSessionKey(course)], historySessionId.value, dateStr, course.start_time, openedFromCell.value);
});

const canCancelSelectedSession = computed(() => {
  const row = cancelTargetSession.value;
  if (!row?.id) return false;
  const st = String(row?.status || '').toLowerCase();
  return st !== 'cancelled' && st !== 'voided';
});

const currentRollCall = computed(() => {
  if (!editingCourseId.value || !editingActionDate.value) return null;
  const c = courses.value.find((item) => item.id === editingCourseId.value);
  if (!c) return null;
  // in-app #690: the badge describes the clicked lesson, like every write from this window.
  const badge = historySessionId.value != null ? lessonStatusBadge(cancelTargetSession.value) : rollCallBadge(c, editingActionDate.value);
  return badge || { kind: 'pending', label: '待', text: '待點名' };
});

// #740 Modals：sessionEdit 分組 props（display 類見 getStudentName 之後）
const sessionEditSession = computed(() => {
  const c = courses.value.find((item) => item.id === editingCourseId.value);
  const roomId = courseRoomKey(c) || roomKey(modalForm.value.room_id);
  const roomName = roomId ? roomCaption([roomId], roomLabels.value) : '';
  const branchName = branchNameMap.value?.[String(props.branchId)] || '';

  return {
    actionDate: editingActionDate.value,
    ...lessonDisplay(modalForm.value.subject, modalForm.value, editingCourseId.value),
    dayName: dayNames[(modalForm.value.day_of_week || 1) - 1] || '',
    endTime: computedMainEndTime.value,
    chargeDisplay: currentSessionChargeDisplay.value,
    conflictWarning: conflictWarning.value,
    isTeacher: isTeacher.value,
    featureSubstituteV2,
    canCancelSession: canCancelSelectedSession.value,
    cancelTargetLabel: cancelTargetLabel(cancelTargetSession.value),
    cancelState: cancelState.value,
    cancelLesson: lessonSnapshot(cancelTargetSession.value, editingCourseId.value),
    canReduce: canReduceContract(props.userRole) && !cancelTargetSession.value?.attendance_sign_in_at
      && sameLessonAsConfirmed(cancelTargetSession.value, cancelConfirmedLesson.value, editingCourseId.value),
    recovery: sessionRecovery.value,
    canMoveContract: isDirectorRole(props.userRole) && !!cancelTargetSession.value?.id,
    canViewHistory: isDirectorRole(props.userRole) && !!editingCourseId.value && !!historySessionId.value,
    moveContract: moveContract.value,
    editingException: !!editingException.value,
    editingExceptionIsExtra: editingExceptionIsExtra.value,
    canDeleteException: !!editingException.value?.original_id && !editingException.value.class_session_id,
    deletingException: deletingException.value,
    exceptionDeleteError: exceptionDeleteError.value,
    evalRecords: courseEvalRecords.value,
    evalStatus: evalRecordsStatus.value,
    roomName,
    branchName,
    rollCallStatus: currentRollCall.value,
  };
});
// These two sheets show a read-only subject. A school's current picker may
// omit a historic label, or offer several subjects with the same key.
const lessonSubjectOptions = computed(() => {
  const value = modalForm.value.subject;
  const label = sessionEditSession.value.subjectLabel;
  return label ? [{ value, label }] : subjectOptions.value;
});

const sessionEditOptions = computed(() => ({
  studentSelectOptions: studentSelectOptions.value,
  subjectOptions: lessonSubjectOptions.value,
  teachers: teachers.value || [],
  settlementDayOptions,
}));

const goToAttendanceFromSession = () => {
  const courseId = editingCourseId.value;
  const base = courses.value.find((c) => c.id === courseId) || {};
  emit('navigate', buildAttendanceNav({
    studentId: modalForm.value.student_id || base.student_id,
    courseId,
    date: editingActionDate.value || '',
  }));
  showModal.value = false;
};

const goToLearningFromSession = () => {
  emit('navigate', { target: 'learning' });
  showModal.value = false;
};

const goToParentMessagesFromSession = () => {
  emit('navigate', { target: 'learning', focus: 'feedback' });
  showModal.value = false;
};

// in-app #690: remember which lesson the confirm named; a refresh in between must not swap it for another one.
const cancelConfirmedLesson = ref(null);
const openCancelConfirm = () => {
  const row = cancelTargetSession.value;
  cancelConfirmedLesson.value = lessonSnapshot(row, editingCourseId.value);
  cancelState.value = { show: !!row?.id, loading: false };
};
async function refreshAfterReduction(result) {
  cancelState.value = { show: false, loading: false };
  showModal.value = false;
  if (result) calendarToast.success('已少算一堂，合約改為 ' + result.after.SessionCount + ' 堂。');
  await loadCourses();
}
const doConfirmCancelSession = async () => {
  const row = cancelTargetSession.value;
  if (cancelState.value.loading) return;
  if (!sameLessonAsConfirmed(row, cancelConfirmedLesson.value, editingCourseId.value)) {
    cancelState.value = { show: false, loading: false };
    calendarToast.warning('這堂課剛剛有變動，請關閉視窗後重新點選。');
    return;
  }
  const confirmed = cancelConfirmedLesson.value;
  const current = captureRequestScope();
  const state = cancelState.value;
  const owns = () => current() && state === cancelState.value && showModal.value && confirmed === cancelConfirmedLesson.value;
  state.loading = true;
  try {
    const token = await getToken();
    if (!owns()) return;
    if (!token) throw new Error('請重新登入');
    if (!sameLessonAsConfirmed(cancelTargetSession.value, confirmed, editingCourseId.value)) {
      state.show = false;
      return calendarToast.warning('這堂課剛剛有變動，請重新點選。');
    }
    const { id: _confirmedId, ...expected } = confirmed;
    const res = await trackedFetch(`/api/v1/class-sessions/${row.id}`, {
      method: 'PATCH',
      headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', Accept: 'application/json' },
      // The server refuses when the lesson is no longer what the confirm showed (retimed, reassigned or marked meanwhile).
      body: JSON.stringify({ status: 'cancelled', expected }),
    });
    if (!res.ok) {
      const err = await res.json().catch(() => ({}));
      throw new Error(err.message || `HTTP ${res.status}`);
    }
    if (!owns()) return;
    const cid = String(confirmed.student_class_id);
    const rows = sessionDatesByCourseId.value[cid];
    if (Array.isArray(rows)) {
      const idx = rows.findIndex(r => sameLessonAsConfirmed(r, confirmed, cid));
      if (idx >= 0) rows[idx] = { ...rows[idx], status: 'cancelled' };
    }
    cancelState.value = { show: false, loading: false };
    showModal.value = false;
  } catch (e) {
    if (owns()) calendarToast.warning(e.message || '取消失敗，請重新核對課表。');
  } finally {
    state.loading = false;
  }
};

// ===== 改到其他合約（主任／超級管理員；同學生同科目，含已結束合約）=====
const makeMoveContract = () => ({
  open: false, loading: false, targets: [], targetId: '', reason: '', submitting: false,
});
const moveContract = ref(makeMoveContract());

const moveContractRequest = async (sessionId, body, method = 'POST') => {
  const token = await getToken();
  const res = await trackedFetch('/api/v1/class-sessions/' + sessionId + '/reassign-contract' + (method === 'GET' ? '-targets' : ''), {
    method,
    headers: {
      Authorization: 'Bearer ' + token, 'Content-Type': 'application/json', Accept: 'application/json',
    },
    ...(method === 'GET' ? {} : { body: JSON.stringify(body) }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.message || 'HTTP ' + res.status);
  return data;
};

const openMoveContract = async () => {
  const row = cancelTargetSession.value;
  if (!row?.id) return;
  moveContract.value = { ...makeMoveContract(), open: true, loading: true };
  try {
    const data = await moveContractRequest(row.id, null, 'GET');
    moveContract.value = { ...moveContract.value, targets: data.data || [], loading: false };
  } catch (e) {
    moveContract.value = makeMoveContract();
    alert(e.message);
  }
};

const submitMoveContract = async () => {
  const row = cancelTargetSession.value;
  const mc = moveContract.value;
  if (!row?.id || !mc.targetId || !mc.reason?.trim() || mc.submitting) return;
  const body = { new_student_class_id: Number(mc.targetId), reason: mc.reason.trim() };
  mc.submitting = true;
  try {
    const preview = await moveContractRequest(row.id, { ...body, dry_run: true });
    const line = (k, label) => label + ' #' + preview.before[k].id + '：已用 ' + preview.before[k].used_sessions
      + ' → ' + preview.after[k].used_sessions + '，剩餘 ' + preview.before[k].remaining_sessions
      + ' → ' + preview.after[k].remaining_sessions;
    const warn = preview.warnings.length ? '\n\n注意：' + preview.warnings.join('；') : '';
    if (!confirm('確定把本堂從合約 #' + preview.old_student_class_id + ' 改到 #' + preview.new_student_class_id + '？\n\n'
      + line('old', '原合約') + '\n' + line('new', '目標合約') + warn + '\n\n'
      + (mc.targets.find((t) => Number(t.id) === body.new_student_class_id)?.other_subject
        ? '這堂會改成另一科的課，當天的代課紀錄會一併收掉，共用堂數不變。如需還原請回報。'
        : '如需還原，再改回原合約即可。'))) {
      mc.submitting = false;
      return;
    }
    const data = await moveContractRequest(row.id, body);
    showModal.value = false;
    await loadCourses();
    alert((data.message || '已改派') + (data.warnings?.length ? '\n注意：' + data.warnings.join('；') : ''));
  } catch (e) {
    mc.submitting = false;
    alert(e.message || '改派失敗，請重新整理後再試');
  }
};

const restoreCancelledSession = async () => {
  const row = cancelTargetSession.value;
  const recovery = sessionRecovery.value;
  if (!row?.id || !recovery.available || recovery.submitting || !recovery.reason?.trim()) return;
  if (!confirm('確定復原這堂課到取消前狀態？系統會同步評量／點名與堂數。')) return;
  try {
    const data = await restoreSessionById(row.id);
    const rows = sessionDatesByCourseId.value[String(editingCourseId.value)];
    const index = Array.isArray(rows)
      ? rows.findIndex((item) => Number(item.id) === Number(row.id))
      : -1;
    if (index >= 0) rows[index] = { ...rows[index], ...(data?.session || {}) };
    showModal.value = false;
    await loadCourses();
    alert(data?.message || '已復原');
  } catch (e) {
    alert(e.message || '復原失敗，請重新整理後再試');
  }
};

// #6468: a sentence typed on the home page opens the same dialogs as a card click.
const { committed: sentenceCommitted } = useScheduleSentence({
  action: computed(() => props.initialAction), branchId: computed(() => props.branchId), clearAction: () => emit('clear-initial-action'),
  calendarLoading, lastCalendarFetch, filterTeacherId, filteredCourses, dateOfDow: getDisplayDateFull, isCancelled: isSessionCancelledOnDate,
  tell: (message) => calendarToast.warning(message), showModal,
  findSessionRow: findSessionRowForCell, selectLesson: onCourseClick, openLeaveModal, openRescheduleModal, rescheduleForm, onRescheduleNewStartChange,
  showLeaveModal, leaveForm, showRescheduleModal, modalForm, openSubstituteV2Modal, showSubstituteV2Modal, substituteV2Context,
  openExtraLesson, showExtraModal, extraForm, openTeacherLeaveBatch, showTeacherLeaveBatchModal, teacherLeavePrefill, peopleLoaded: computed(() => teachersLoaded.value && allStudents.value.length > 0),
  openNewCourse: ({ dow, newDate, newStart, newTeacherId, subject }) => { onSlotClick(dow, 0, newDate, newTeacherId); Object.assign(modalForm.value, { start_time: newStart, course_start_date: newDate, course_subject: subject }); } });

// ===== Right-click context menu =====
const onCourseRightClick = (course, date, event) => {
  event.preventDefault();
  event.stopPropagation();
  if (!canOpenLesson(course, date)) {
    contextMenu.value.show = false;
    return;
  }
  const x = event.clientX;
  const y = event.clientY;
  contextMenu.value = { show: true, x, y, course, date };
};

// ===== Drag-to-Reschedule =====
const onCourseDragStart = (course, date, event) => {
  if (!canOpenLesson(course, date)) {
    event.preventDefault();
    draggingCourse.value = null;
    return;
  }
  draggingCourse.value = { course, originalDate: date };
  event.dataTransfer.effectAllowed = 'move';
};

const onSlotDrop = (dow, h, targetDate, teacherId) => {
  if (!draggingCourse.value) return;
  const { course, originalDate } = draggingCourse.value;
  draggingCourse.value = null;
  dragOverSlot.value = null;
  if (!canOpenLesson(course, originalDate)) return;
  const action = resolveCalendarDropAction({
    originalDate,
    targetDate,
    originalStart: course.start_time,
    targetHour: h,
    currentTeacherId: course.teacher_id,
    targetTeacherId: teacherId,
  });
  if (action.kind === 'noop') return;

  const newStart = `${String(h).padStart(2, '0')}:00`;
  const dur = course.duration_hours || 2;
  const newEnd = computeEndTime(newStart, dur);

  // Any teacher change belongs to the atomic substitute workflow. When the
  // drop also changes date/time, that endpoint performs both changes in one
  // transaction and keeps attendance/evaluation ownership aligned.
  if (!isTeacher.value && action.kind === 'substitute') {
    openSubstituteFromDrag(course, originalDate, teacherId, action.timeChanged ? {
      date: targetDate,
      startTime: newStart,
      endTime: newEnd,
    } : null);
    return;
  }

  const baseId = course.is_exception ? course.student_course_id : course.id;
  const baseCourse = courses.value.find(c => c.id === baseId) || course;
  beginReschedule({
    student_id: course.student_id,
    subject: course.subject,
    course_id: baseId,
    original_day: course.day_of_week,
    original_start: course.start_time,
    original_end: course.end_time,
    original_date: originalDate,
    new_date: targetDate,
    new_day_of_week: dow,
    new_start: newStart,
    new_end: computeEndTime(newStart, dur),
    teacher_id: teacherId || course.teacher_id || baseCourse.teacher_id || '',
    class_type: course.class_type || baseCourse.class_type || 'one_on_one',
    duration_hours: dur,
  });
};

// ===== Helpers =====
const getStudentName = (sid) => {
  const s = allStudents.value.find(s => s.id === sid);
  return s ? s.name : '—';
};

const reloadCalendarData = () => reloadCalendarDataCore(loadRooms, loadSubjects);

watch([() => props.branchId, () => props.userId, () => props.userRole], () => {
  calendarWorkflowStarts.clear();
  showModal.value = false;
  showRescheduleModal.value = false;
  showLeaveModal.value = false;
  showExtraModal.value = false;
  showSubstituteModal.value = false;
  showSubstituteV2Modal.value = false;
  draggingCourse.value = null;
  dragOverSlot.value = null;
  contextMenu.value = { show: false, x: 0, y: 0, course: null, date: null };
  // Do not expose the last campus's course fallback while the new requests are pending.
  // Clear local state without emitting a dismissal for the new campus notification.
  focusedCalendarCourseId.value = null;
  calendarFocusMessage.value = '';
  consumedCalendarFocusKey.value = '';
  studentSearch.value = '';
  showCalendarPrint.value = false;
  courses.value = [];
  allStudents.value = [];
  allCoursesUnfiltered.value = [];
  exceptions.value = [];
  sessionDatesByCourseId.value = {};
  lastCalendarFetch.value = null;
  teachers.value = [];
  roomFilter.value = '';
  roomList.value = [];
  pickerRoomList.value = [];
  reloadCalendarData();
  void loadPartnerCampuses();
});

watch(
  [displayYear, displayMonth, displayWeek, weekOffset],
  () => {
    const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
    const token = session?.access_token || '';
    const branchOk = Number(props.branchId || 0) > 0;
    const teacherOk = isTeacher.value && currentTeacherId.value;
    if (!token || (!branchOk && !teacherOk)) return;
    // TD-062 Phase 1：目標週若仍在上次抓取視窗內（同分校），跳過網路重抓——
    // 既有 courses/exceptions/sessionDates 已涵蓋此範圍，reactive computed 會直接重渲染。
    // 保守判斷：缺快取、跨分校、或超出視窗一律重抓；mutation 路徑不經此處（仍完整重抓）。
    if (isRangeWithinFetchedBounds(getVisibleWeekRangeYmd(), lastCalendarFetch.value, props.branchId)) {
      return;
    }
    loadCourses();
  },
);

watch(() => props.resetWeekToken, () => { focusCalendarToday(); if (props.initialDate) jumpToDateWeek(props.initialDate); }, { immediate: true }); // kept alive, this runs after the focus watcher: keep the asked-for date
watch(
  [selectedDateStr, dayViewTeacherColumns, () => props.branchId, isWeekOverview, isTeacher],
  loadCrossCampusBusySlots,
  { immediate: true },
);
watch(() => props.initialTeacherId, (id) => {
  if (id != null && id !== '') {
    filterTeacherId.value = String(id);
    weekViewTeacherIds.value = [id];
    emit('clear-initial-teacher');
  }
}, { immediate: true });
watch(() => props.initialIntent, (intent) => {
  if (!intent) return;
  if (intent === 'quick-add') selectCalendarFlowStep('create');
  else if (intent === 'reschedule') selectCalendarFlowStep('reschedule');
  emit('clear-initial-intent');
}, { immediate: true });
watch([() => props.initialStudentId, () => props.initialCourseId, () => props.initialDate,
  courses, sessionDatesByCourseId, calendarLoading, lastCalendarFetch], () => {
  if (!props.initialStudentId && !props.initialCourseId && !props.initialDate) consumedCalendarFocusKey.value = '';
  applyCalendarFocus();
}, { immediate: true });
watch([visibleTeachers, teacherChips], ([list, chips]) => {
  if (!Array.isArray(list) || list.length === 0) {
    weekViewTeacherIds.value = [];
    return;
  }
  const visibleIds = new Set(list.map(t => String(t.id)));
  if (filterTeacherId.value && !visibleIds.has(String(filterTeacherId.value))) {
    filterTeacherId.value = '';
  }
  const selectableIds = filterTeacherId.value ? visibleIds : new Set(chips.map(t => String(t.id)));
  const cleaned = weekViewTeacherIds.value.filter(id => selectableIds.has(String(id)));
  if (cleaned.length !== weekViewTeacherIds.value.length) {
    weekViewTeacherIds.value = cleaned;
  }
});
watch(() => displayWeek.value, () => { weekOffset.value = 0; });
// 日檢視：日期／資料載入完成後，捲到當天最早一堂課上方約 1 小時（無課則預設 14:00）
watch([selectedDateStr, calendarLoading, isWeekOverview, viewMode], async ([, loading]) => {
  if (loading || isWeekOverview.value || viewMode.value !== 'week') return;
  await nextTick();
  const el = dayGridScrollEl.value;
  if (!el) return;
  const startHours = filteredCourses.value
    .filter(c => c.day_of_week === selectedDow.value && !isSessionCancelledOnDate(c, selectedDateStr.value))
    .map(c => parseHour(c.start_time));
  el.scrollTop = dayViewScrollTop(startHours, hours[0]);
}, { immediate: true, flush: 'post' });
watch(
  [displayYear, displayMonth, displayWeek, weekOffset, selectedDayIdx],
  () => {
    const focused = getDisplayDateFull(selectedDow.value);
    if (focused) jumpToDate.value = focused;
  },
  { immediate: true }
);
watch(showModal, (v) => {
  if (!v) {
    cancelState.value = { show: false, loading: false };
    resetSessionRecovery();
    moveContract.value = makeMoveContract();
  }
});

watch(isWeekOverview, () => {
  // Multi-select: no need to auto-select first teacher; empty = show all
});
watch(isTeacher, (val) => {
  if (val) {
    isWeekOverview.value = true;
  }
});
// A legacy follow-up dialog has no Reka trigger. Hand focus to its title when the sheet finishes closing.
function focusLessonFollowup(event) {
  const title = document.querySelector('[data-calendar-lesson-followup] h3, [data-calendar-lesson-followup] [data-slot="dialog-title"]');
  if (!title) return;
  event.preventDefault();
  title.tabIndex = -1;
  title.style.outline = 'none'; // a heading is not a control; the focus move is for screen readers
  title.focus({ preventScroll: true });
}
const onDocClick = (e) => {
  if (e.button === 0) contextMenu.value.show = false;
};
const onDocContextMenu = (e) => {
  if (e.target.closest && e.target.closest('.context-menu')) return;
  if (e.target.closest && e.target.closest('.course-block')) return;
  contextMenu.value.show = false;
};
const onDocKeydown = (e) => { if (e.key === 'Escape') contextMenu.value.show = false; };
function addContextMenuListeners() {
  document.addEventListener('click', onDocClick);
  document.addEventListener('contextmenu', onDocContextMenu);
  document.addEventListener('keydown', onDocKeydown);
}
function removeContextMenuListeners() {
  document.removeEventListener('click', onDocClick);
  document.removeEventListener('contextmenu', onDocContextMenu);
  document.removeEventListener('keydown', onDocKeydown);
}
onMounted(() => {
  reloadCalendarData();
  void loadPartnerCampuses();
  // 僅在左鍵點擊時關閉右鍵選單，避免右鍵觸發的後續事件誤關選單
  addContextMenuListeners();
});
// Kept alive by App.vue: listeners follow the page being visible (and are no longer leaked on unmount).
// Stale-while-revalidate: on coming back, refetch in the background (bypasses lastCalendarFetch, no overlay).
let calendarActivatedOnce = false;
onActivated(() => {
  addContextMenuListeners();
  if (calendarActivatedOnce) { void loadCourses({ quiet: true }); void loadCalendarStudents(); void loadPartnerCampuses(); }
  calendarActivatedOnce = true;
});
onDeactivated(() => {
  removeContextMenuListeners();
  showCalendarPrint.value = false; // CalendarPrintDialog has its own Teleport + keydown listener; close via its normal path
});
onUnmounted(removeContextMenuListeners);
// #6189: a report sent from this page names the week, day and lesson that was open (ids and dates only).
onUnmounted(registerPageDiagnostics('calendar', () => ({
  weekOffset: weekOffset.value,
  day: selectedDateStr.value,
  open: showModal.value ? { studentClassId: editingCourseId.value, date: editingActionDate.value || null, sessionId: editingCourseId.value ? historySessionId.value : null } : null, // a new-lesson dialog has no lesson yet
})));
</script>

<style scoped>
/* Only replace the floating launcher while both controls are mounted. Keep its saved position. */
.calendar-feedback { display: none; }
@media (max-width: 768px) {
  :global(body:has(.bug-launcher .fab) .calendar-feedback) { display: inline-flex; }
  :global(body:has([data-calendar-feedback]) .bug-launcher .fab) { display: none; }
}

/* ----- 字體與排版基底 ----- */
.week-view { position: relative; }
.calendar-loading-overlay {
  position: absolute;
  inset: 0;
  z-index: 5;
  padding: 72px 16px 0;
  background: color-mix(in srgb, var(--ds-canvas) 85%, transparent);
  pointer-events: none;
}
.calendar-loading-rows {
  animation: calendar-loading-reveal 0s 300ms backwards;
}
@keyframes calendar-loading-reveal {
  from { opacity: 0; }
  to { opacity: 1; }
}
.calendar-state-error {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
  padding: 10px 12px;
  border: 1px solid var(--ds-danger-border, var(--border-color, var(--ds-canvas-soft)));
  border-radius: var(--ds-radius-md);
  background: var(--ds-danger-wash, var(--ds-canvas-soft));
  color: var(--ds-danger, var(--ds-ink));
  font-size: 13px;
}
.smart-cal-top,
.week-view,
.teacher-view {
  font-size: 14px;
  line-height: 1.5;
  letter-spacing: 0.01em;
}
.smart-cal-top *,
.week-view *,
.teacher-view * {
  box-sizing: border-box;
}

/* ----- Top / Header ----- */
.smart-cal-top {
  margin-bottom: 24px;
  max-width: 100%;
  min-width: 0;
}
.calendar-process-disclosure {
  margin: 0 0 16px;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-lg, 12px);
  background: var(--ds-canvas-soft);
}
.calendar-process-disclosure summary {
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
.calendar-process-disclosure summary::-webkit-details-marker { display: none; }
.calendar-process-disclosure summary > .material-symbols-outlined { color: var(--ds-ink-mute); font-size: 18px; }
.calendar-process-disclosure summary > .material-symbols-outlined:last-child { transition: transform 160ms ease; }
.calendar-process-disclosure[open] summary > .material-symbols-outlined:last-child { transform: rotate(180deg); }
.calendar-process-disclosure summary:focus-visible { outline: 3px solid var(--ds-info-wash); outline-offset: 2px; border-radius: 5px; }
.calendar-process-disclosure__title { color: var(--ds-ink); }
.calendar-process-disclosure__hint { overflow: hidden; color: var(--ds-ink-mute); font-size: 11px; font-weight: 500; text-overflow: ellipsis; white-space: nowrap; }
.calendar-process-disclosure > .operations-quick-start { margin: 0 12px 12px; }
.smart-cal-header {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 24px;
  margin-bottom: 16px;
}
.smart-cal-heading-copy { min-width: 0; }
.smart-cal-kicker {
  margin: 0 0 4px;
  color: var(--ds-primary-text);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}
.smart-cal-title {
  margin: 0;
  font-size: 1.375rem;
  font-weight: 700;
  line-height: 1.3;
  color: var(--text-color, var(--ds-ink));
  letter-spacing: -0.02em;
}
.smart-cal-context {
  margin: 5px 0 0;
  color: var(--text-light, var(--ds-ink-mute));
  font-size: 13px;
  line-height: 1.4;
}
.calendar-workflow-hint {
  margin: -12px 0 16px;
  padding: 9px 12px;
  border-left: 3px solid var(--ds-cta);
  border-radius: 0 var(--ds-radius-sm, 6px) var(--ds-radius-sm, 6px) 0;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-secondary);
  font-size: 12px;
  line-height: 1.5;
}
.calendar-focus-context {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: -8px 0 16px;
  padding: 9px 12px;
  border: 1px solid color-mix(in srgb, var(--ds-cta) 35%, var(--ds-hairline));
  border-radius: var(--ds-radius-sm, 6px);
  background: var(--ds-primary-wash, var(--ds-canvas-soft));
  color: var(--ds-ink-secondary);
  font-size: 12px;
}
.calendar-focus-context .material-symbols-outlined { color: var(--ds-cta); font-size: 18px; }
.calendar-focus-context button {
  margin-left: auto;
  border: 0;
  background: transparent;
  color: var(--ds-cta);
  font-size: 12px;
  font-weight: 800;
  cursor: pointer;
}
.smart-cal-header-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}
.calendar-today-btn {
  min-height: 36px;
  padding: 7px 13px;
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: var(--ds-radius-md);
  background: var(--ds-canvas);
  color: var(--text-color, var(--ds-ink));
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}
.calendar-today-btn:hover,
.calendar-today-btn:focus-visible {
  border-color: var(--ds-primary, var(--ds-ink-mute));
  background: var(--ds-primary-wash, var(--ds-canvas-soft));
}
.smart-cal-toolbar {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 0;
  padding: 12px 16px;
  background: var(--ds-canvas);
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 12px;
  box-shadow: 0 1px 2px rgba(0,0,0,0.04);
  min-width: 0;
  max-width: 100%;
  overflow-x: hidden;
}
.calendar-secondary-controls-disclosure {
  min-width: 0;
  max-width: 100%;
}
.calendar-secondary-controls-summary {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 40px;
  padding: 8px 4px;
  color: var(--text-color, var(--ds-ink));
  cursor: pointer;
  list-style: none;
  user-select: none;
}
.calendar-secondary-controls-summary::-webkit-details-marker { display: none; }
.calendar-secondary-controls-summary:focus-visible {
  outline: 2px solid var(--primary, var(--ds-ink-mute));
  outline-offset: 2px;
  border-radius: 6px;
}
.calendar-secondary-controls-summary__title {
  font-size: 13px;
  font-weight: 700;
}
.calendar-secondary-controls-summary__hint,
.calendar-secondary-controls-summary__status {
  font-size: 12px;
  color: var(--text-light, var(--ds-ink-mute));
}
.calendar-secondary-controls-summary__status {
  margin-left: auto;
  white-space: nowrap;
}
.calendar-secondary-controls-summary__icon {
  color: var(--text-light, var(--ds-ink-mute));
  transition: transform 0.2s ease;
}
.calendar-secondary-controls-disclosure[open] .calendar-secondary-controls-summary__icon {
  transform: rotate(180deg);
}
.smart-cal-toolbar .jump-date-input { width: auto; }
.toolbar-row-primary {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px 20px;
  row-gap: 10px;
  min-width: 0;
  max-width: 100%;
}
.toolbar-row-secondary {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 10px;
  padding-top: 14px;
  margin-top: 10px;
  border-top: 1px solid var(--border-color, var(--ds-canvas-soft));
  min-width: 0;
  max-width: 100%;
}
.toolbar-secondary-line--meta {
  min-width: 0;
}
.toolbar-secondary-line--filters {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 10px 12px;
  align-items: start;
  width: 100%;
  min-width: 0;
}
.toolbar-secondary-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 12px;
  min-width: 0;
}
.toolbar-secondary-meta .rc-legend {
  margin-left: 0;
}
.toolbar-secondary-mid {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 10px;
  min-width: 0;
  max-width: 100%;
}
.toolbar-secondary-actions {
  display: flex;
  flex-wrap: nowrap;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
  flex-shrink: 0;
  justify-self: end;
}
/* var(--ds-warning) Step 4c：.week-teacher-chip* 已隨 markup 搬移至 components/calendar/WeekTeacherChips.vue */
/* var(--ds-warning) Step 5：.cb-teacher-tag 已搬移至 components/calendar/CourseBlockContent.vue */
.week-overview-body {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.week-overview-context-bar {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 8px 12px;
  padding: 8px 12px;
  background: var(--bg-muted, var(--ds-canvas-soft));
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 10px;
  font-size: 14px;
  color: var(--text-light, var(--ds-ink-mute));
}
.week-overview-context-kicker {
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.04em;
  color: var(--text-light, var(--ds-ink-mute));
  text-transform: uppercase;
}
.week-overview-context-name {
  font-size: 15px;
  font-weight: 700;
  color: var(--text-color, var(--ds-ink));
}
.week-overview-empty {
  padding: 28px 20px !important;
}
.icon-btn {
  width: 34px;
  height: 34px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 8px;
  background: var(--ds-canvas);
  font-size: 1.25rem;
  line-height: 1;
  color: var(--text-color);
  cursor: pointer;
  transition: background 0.2s, border-color 0.2s;
}
.icon-btn:hover {
  background: var(--bg-muted, var(--ds-canvas-soft));
  border-color: var(--border, var(--ds-canvas-soft));
}
/* var(--ds-warning) Step 4d：.week-nav* / .week-select 已隨 markup 搬移至 components/calendar/WeekNavBar.vue */
.month-display {
  min-width: 82px;
  text-align: center;
  font-size: 14px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--text-color);
}
.day-nav-bar {
  display: flex;
  align-items: center;
  gap: 6px;
}
.day-date-input {
  padding: 5px 10px;
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 8px;
  font-size: 14px;
  background: var(--ds-canvas);
  color: var(--text-color);
  cursor: pointer;
}
.week-stat {
  font-size: 14px;
  line-height: 1.4;
  color: var(--text-light, var(--ds-ink-mute));
  white-space: nowrap;
}
.week-stat b { color: var(--text-color); font-weight: 700; }
.btn-icon-text {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  white-space: nowrap;
}
.btn-icon-text .btn-icon {
  font-size: 18px;
  line-height: 1;
  font-variation-settings: 'FILL' 1, 'wght' 500, 'GRAD' 0, 'opsz' 20;
}
.btn-icon-text .btn-text { font-weight: 600; }
.btn-primary {
  padding: 10px 20px;
  border: none;
  border-radius: 10px;
  background: var(--primary, var(--ds-ink-mute));
  color: var(--ds-canvas);
  font-size: 14px;
  font-weight: 600;
  line-height: 1.4;
  cursor: pointer;
  transition: background 0.2s, transform 0.1s;
}
.btn-primary:hover { filter: brightness(1.08); }
.btn-primary:active { transform: scale(0.98); }

/* ----- Day Tabs ----- */
/* var(--ds-warning) Step 4b：.day-tabs-bar / .day-tab*（base + 768px RWD）已隨 markup 搬移至
   components/calendar/DayTabsBar.vue（.active 改由 activeIdx 驅動） */

/* ----- Week/Teacher Grid View ----- */
.week-view {
  background: var(--ds-canvas);
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 14px;
  box-shadow: 0 1px 3px rgba(0,0,0,0.06);
  overflow: hidden;
}
.teacher-grid-wrapper {
  max-height: min(76vh, 820px);
  overflow: auto;
  -webkit-overflow-scrolling: touch;
}
.teacher-grid {
  display: grid;
  min-width: 0;
}
.teacher-grid { --teacher-header-height: 64px; }
.teacher-grid-compact { --teacher-header-height: 56px; }
.teacher-grid .col-header-blank { height: var(--teacher-header-height); }
/* var(--ds-warning) Step 4a：teacher-col-header/-avatar/-name/-room 的 compact 變體已移至 TeacherColumnHeader.vue（改 prop 驅動） */
.teacher-grid.teacher-grid-compact .course-block {
  padding: 4px 3px;
  border-radius: 6px;
}
.course-block--split {
  padding: 3px 3px;
  border-radius: 6px;
  min-width: 0;
}
/* var(--ds-warning) Step 5：compact cb-* 已改 prop 驅動（.cbc-compact），移至 CourseBlockContent.vue */
.time-col {
  position: sticky;
  left: 0;
  z-index: 15;
  border-right: 1px solid var(--border-color, var(--ds-canvas-soft));
  background: var(--bg-muted, var(--ds-canvas-soft));
}
.col-header-blank {
  height: 64px;
  border-top: 3px solid transparent;
  border-bottom: 1px solid var(--border-color, var(--ds-canvas-soft));
  position: sticky;
  top: 0;
  left: 0;
  z-index: 25;
  background: var(--bg-muted, var(--ds-canvas-soft));
}
.time-label {
  height: 56px;
  display: flex;
  align-items: flex-start;
  justify-content: flex-end;
  padding: 8px 10px 0 0;
  font-size: 12px;
  font-weight: 500;
  line-height: 1.3;
  color: var(--text-light, var(--ds-ink-mute));
  border-top: 1px solid var(--border-color, var(--ds-canvas-soft));
}
.teacher-col {
  border-right: 1px solid var(--border-color, var(--ds-canvas-soft));
  min-width: 0;
}
.teacher-col:last-child { border-right: none; }
/* var(--ds-warning) Step 4a：.teacher-col-header / -avatar / -info / -name / -room（base + compact + RWD）
   已隨 markup 搬移至 components/calendar/TeacherColumnHeader.vue */
.slot {
  height: 56px;
  border-top: 1px solid var(--border-color, var(--ds-canvas-soft));
  position: relative;
  cursor: pointer;
  transition: background 0.15s;
}
.slot.slot-cross-campus-busy {
  background: repeating-linear-gradient(
    135deg,
    transparent 0,
    transparent 5px,
    rgba(220, 38, 38, 0.08) 5px,
    rgba(220, 38, 38, 0.08) 10px
  );
  outline: 1px dashed rgba(220, 38, 38, 0.65);
  outline-offset: -3px;
}
.slot.slot-cross-campus-busy::after {
  content: '跨校忙碌';
  position: absolute;
  top: 4px;
  right: 5px;
  z-index: 1;
  padding: 1px 4px;
  border-radius: 4px;
  color: var(--ds-danger, #b91c1c);
  background: var(--ds-canvas, #fff);
  font-size: 10px;
  font-weight: 700;
  pointer-events: none;
}
.slot:hover { background: var(--ds-warning-wash); }
.slot.no-click { cursor: default; }
.slot.no-click:hover { background: transparent; }

/* Course Block */
/* 試聽暫留 (in-app #575): a reserved slot, not a lesson — dashed outline, no teacher colour. */
.trial-hold-block {
  position: absolute;
  left: 3px;
  right: 3px;
  z-index: 2;
  min-height: 20px;
  padding: 2px 6px;
  border: 1.5px dashed var(--ds-warning);
  border-radius: var(--ds-radius-lg);
  background: var(--ds-warning-wash);
  color: var(--ds-ink);
  font-size: var(--ds-font-size-xs);
  line-height: 1.35;
  text-align: left;
  overflow: hidden;
  cursor: pointer;
}
.trial-hold-block:focus-visible { outline: 2px solid var(--ds-primary); outline-offset: 1px; }
.course-block {
  container: course-card / size;
  position: absolute;
  left: 3px;
  right: 3px;
  top: 3px;
  border-radius: 8px;
  padding: 5px 6px;
  color: var(--ds-canvas);
  font-size: 11px;
  line-height: 1.35;
  cursor: pointer;
  overflow: hidden;
  z-index: 2;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
  transition: transform 0.12s, box-shadow 0.12s;
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  user-select: none;
  min-height: 44px;
}
.course-block:hover {
  transform: translateY(-1px);
  box-shadow: 0 4px 12px rgba(0,0,0,0.22);
  z-index: 5;
}
.course-block:focus-visible {
  outline: 2px solid var(--ds-cta);
  outline-offset: 2px;
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25);
  z-index: 6;
}
.course-block:active {
  transform: scale(0.98);
}
.course-block--focused {
  outline: 3px solid var(--ds-cta);
  outline-offset: 2px;
  z-index: 4;
}
/* var(--ds-warning) Step 5：.cb-student / .cb-detail / .cb-type 已搬移至 CourseBlockContent.vue */
.rc-tag {
  position: absolute;
  top: 2px;
  right: 3px;
  font-size: 9px;
  font-weight: 700;
  line-height: 1;
  padding: 1px 4px;
  border-radius: 4px;
  pointer-events: none;
}
.rc-done  { background: var(--ds-success-wash); color: var(--ds-success-text); }
.rc-missed { background: var(--ds-warning-wash); color: var(--ds-warning-text); }
.rc-leave { background: var(--ds-surface-2); color: var(--ds-ink); }
.rc-cancelled { background: var(--ds-surface-2); color: var(--ds-ink); font-size: 8px; }
.rc-upcoming { background: var(--ds-canvas); color: var(--ds-ink-mute); box-shadow: inset 0 0 0 1px var(--ds-ink-mute); }
.rc-eval-missing { background: var(--ds-danger-wash); color: var(--ds-danger-text); }
.rc-tag-second { top: auto; bottom: 2px; }
.rc-legend {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  color: var(--text-muted, var(--ds-ink-mute));
  margin-left: 8px;
}
.rc-legend .rc-tag { position: static; display: inline-block; }

/* Toolbar filter input */
.toolbar-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  min-width: 0;
  width: 100%;
}
/* PRD-G (2026-04-18 晚)：只看有課老師 toggle 排版修正。
   舊版 overflow-wrap:anywhere + flex-shrink:0 會讓 min-content=1 字元寬，
   造成中文字元於寬螢幕也被逐字折行變成直書（「只 顯 示 今 日 有 課 老 師」），整體很醜。
   改為固定單行 nowrap + flex:0 0 auto；平板窄螢幕時單獨佔整列並允許自然換行。*/
.toolbar-filters .toolbar-hide-empty-toggle {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 0 12px;
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 8px;
  font-size: 13px;
  line-height: 1.2;
  background: var(--ds-canvas);
  color: var(--text, var(--ds-ink));
  cursor: pointer;
  user-select: none;
  height: 38px;
  box-sizing: border-box;
  flex: 0 0 auto;
  white-space: nowrap;
  transition: border-color 0.15s, background 0.15s;
}
.toolbar-filters .toolbar-hide-empty-toggle:hover {
  border-color: var(--primary, var(--ds-ink-mute));
  background: var(--ds-canvas-soft);
}
.toolbar-filters .toolbar-hide-empty-toggle input[type="checkbox"] {
  accent-color: var(--primary, var(--ds-ink-mute));
  margin: 0;
  flex-shrink: 0;
  width: 16px;
  height: 16px;
  cursor: pointer;
}
/* 平板（iPad portrait ~768px 至 1024px）：toggle 獨佔一列以避免擠壓；touch target ≥44px。 */
@media (max-width: 1024px) {
  .toolbar-filters .toolbar-hide-empty-toggle {
    flex: 1 1 100%;
    height: auto;
    min-height: 44px;
    padding: 8px 12px;
    justify-content: flex-start;
    white-space: normal;
  }
}

/* ----- Teacher View ----- */
.teacher-view { padding: 0; }
.teacher-empty {
  padding: 48px 24px;
  text-align: center;
  font-size: 15px;
  color: var(--text-light, var(--ds-ink-mute));
  background: var(--ds-canvas);
  border: 1px dashed var(--border-color, var(--ds-canvas-soft));
  border-radius: 14px;
}
/* Drag-to-reschedule */
.slot.drag-over {
  background: var(--ds-canvas-soft) !important;
  outline: 2px dashed var(--ds-ink-mute);
  outline-offset: -2px;
}
.course-block[draggable="true"] { cursor: grab; }
.course-block[draggable="true"]:active { cursor: grabbing; }

/* Right-click context menu */
.context-menu {
  position: fixed;
  z-index: 9999;
  background: var(--ds-canvas);
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 10px;
  box-shadow: 0 4px 20px rgba(0,0,0,0.15);
  padding: 4px 0;
  min-width: 120px;
  overflow: hidden;
}
.ctx-item {
  display: block;
  width: 100%;
  padding: 9px 16px;
  text-align: left;
  border: none;
  background: none;
  cursor: pointer;
  font-size: 13px;
  font-weight: 500;
  color: var(--text-color, var(--ds-ink));
  transition: background 0.15s;
}
.ctx-item:hover { background: var(--ds-canvas-soft); }
.ctx-cancel { color: var(--text-light, var(--ds-ink-mute)); }
.ctx-cancel:hover { background: var(--ds-danger-wash); color: var(--ds-danger); }

/* ── Tablet Responsive ── */
@media (max-width: 1100px) {
  .teacher-col { min-width: 0; }
  /* 確保欄位維持 minmax 最小值，避免於平板寬度下被壓縮至溢出；外層 wrapper 已 overflow-x: auto */
  .teacher-grid { min-width: max-content; }
}

/* ── Tablet (iPad portrait, sidebar-aware ~520-650px content) ── */
@media (max-width: 900px) {
  .week-overview-grid { min-width: 540px; }
  .day-col { min-width: 66px; }
  .day-col-name { font-size: 12px; }
  .day-col-date { font-size: 10px; }
  .day-col-badge { min-width: 14px; height: 14px; font-size: 8px; top: 3px; right: 3px; }
  /* 平板下固定欄寬避免壓縮，讓 wrapper 水平捲動 */
  .teacher-grid { min-width: max-content; }
  .teacher-grid { --teacher-header-height: 56px; }
  .course-block { font-size: 10px; padding: 4px 4px; border-radius: 6px; }
  .time-col { min-width: 40px; width: 40px; }
  .time-label { font-size: 10px; padding: 4px 2px 0 0; }
}

@media (max-width: 600px) {
  .calendar-secondary-controls-summary {
    flex-wrap: wrap;
    gap: 4px 8px;
  }
  .calendar-secondary-controls-summary__hint {
    flex-basis: calc(100% - 32px);
    margin-left: 32px;
  }
  .calendar-secondary-controls-summary__status {
    margin-left: auto;
  }
  .toolbar-secondary-line--filters {
    grid-template-columns: 1fr;
  }
  .toolbar-secondary-actions {
    justify-self: stretch;
    width: 100%;
    flex-wrap: wrap;
    justify-content: flex-end;
  }
}

/* ── Mobile Responsive ── */
@media (max-width: 768px) {
  .smart-cal-header {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }
  .smart-cal-header-actions { justify-content: space-between; }
  .teacher-col { min-width: 80px; }
  .week-view { overflow-x: auto; }
  .teacher-grid-wrapper { overflow-x: auto; }
  .teacher-grid { min-width: max-content; }
  .teacher-grid { --teacher-header-height: 56px; }
  .time-col { min-width: 40px; width: 40px; }
  .time-label { font-size: 10px; padding: 4px 2px 0 0; }
  .course-block {
    font-size: 10px;
    padding: 3px 4px;
    border-radius: 6px;
  }
}

/* ── Phone ── */
@media (max-width: 640px) {
  .smart-cal-header {
    flex-direction: column;
    align-items: stretch;
    gap: 8px;
    padding: 0;
  }
  .smart-cal-title { font-size: 1rem; }
  .smart-cal-context { font-size: 12px; }
  .smart-cal-header-actions { gap: 8px; }
  .calendar-today-btn { min-height: 40px; }
  .toolbar-filters {
    width: 100%;
  }
  .teacher-col { min-width: 0; }
  .time-col { min-width: 36px; width: 36px; }
  .time-label { font-size: 9px; padding: 2px 1px 0 0; }
  .teacher-grid { --teacher-header-height: 52px; }
  .course-block { font-size: 9px; padding: 2px 3px; border-radius: 4px; min-height: 44px; }
}

@media (max-width: 480px) {
  .smart-cal-title { font-size: 1.1rem; }
  .slot { min-height: 40px; }
}

.btn-secondary {
  padding: 8px 14px;
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 10px;
  background: var(--ds-canvas);
  color: var(--text-color, var(--ds-ink));
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: background 0.2s, border-color 0.2s;
}
.btn-secondary:hover { background: var(--bg-muted, var(--ds-canvas-soft)); }

.btn-sm { padding: 5px 12px; font-size: 12px; border-radius: 6px; }

/* ----- Room Manager Panel ----- */
.room-manager-panel {
  background: var(--ds-canvas);
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 12px;
  margin-bottom: 12px;
  box-shadow: 0 1px 3px rgba(0,0,0,0.06);
}
.room-manager-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 16px;
  border-bottom: 1px solid var(--border-color, var(--ds-canvas-soft));
}
.room-manager-header h3 {
  font-size: 15px;
  font-weight: 700;
  margin: 0;
}
.room-manager-body { padding: 12px 16px; }
.room-table {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 12px;
  font-size: 13px;
}
.room-table th {
  text-align: left;
  padding: 6px 8px;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-light, var(--ds-ink-mute));
  border-bottom: 1px solid var(--border-color, var(--ds-canvas-soft));
}
.room-table td {
  padding: 8px 8px;
  border-bottom: 1px solid var(--ds-canvas-soft);
}
.room-action-btn {
  padding: 3px 10px;
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 6px;
  background: var(--ds-canvas);
  font-size: 12px;
  cursor: pointer;
  margin-right: 4px;
  transition: background 0.15s;
}
.room-action-btn:hover { background: var(--bg-muted, var(--ds-canvas-soft)); }
.room-action-btn.danger { color: var(--ds-danger); border-color: var(--ds-danger); }
.room-action-btn.danger:hover { background: var(--ds-danger-wash); }
.room-empty-hint {
  color: var(--text-light, var(--ds-ink-mute));
  font-size: 13px;
  margin-bottom: 12px;
}
.room-form {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.room-input {
  padding: 6px 10px;
  border: 1px solid var(--border-color, var(--ds-canvas-soft));
  border-radius: 6px;
  font-size: 13px;
  background: var(--ds-canvas);
}

/* ----- Week Overview Grid ----- */
.week-overview-grid-wrapper {
  container: calendar-week / inline-size;
  max-height: min(76vh, 820px);
  overflow: auto;
  -webkit-overflow-scrolling: touch;
  scroll-behavior: smooth;
}
.week-overview-grid {
  display: grid;
  grid-template-columns: 60px repeat(7, 1fr);
  min-width: 700px;
}
.day-col {
  border-right: 1px solid var(--border-color, var(--ds-canvas-soft));
  min-width: 90px;
}
.day-col:last-child { border-right: none; }
.day-col-header {
  height: 64px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  padding: 8px 6px;
  background: var(--bg-muted, var(--ds-canvas-soft));
  border-bottom: 1px solid var(--border-color, var(--ds-canvas-soft));
  position: sticky;
  top: 0;
  z-index: 10;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}
.day-col-header.day-col-today {
  background: var(--ds-primary-wash);
  border-bottom-color: var(--ds-primary);
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
}
.day-col-header.day-col-selected:not(.day-col-today) {
  background: var(--ds-canvas-soft);
  box-shadow: 0 -3px 0 var(--ds-ink-mute) inset;
}
.day-col-today .day-col-name {
  color: var(--ds-primary-text);
}
.day-col-today .day-col-date {
  color: var(--ds-primary-text);
  font-weight: 600;
}
.day-col-name {
  line-height: 1.15;
  font-size: var(--tpl-text-body);
  font-weight: 700;
  color: var(--text-color, var(--ds-ink));
}
.day-col-date {
  line-height: 1.15;
  white-space: nowrap;
  font-size: var(--tpl-text-caption);
  color: var(--text-light, var(--ds-ink-mute));
  display: flex;
  align-items: center;
  gap: 2px;
}
.day-col-today-pill {
  display: inline-block;
  font-size: 10px;
  font-weight: 700;
  padding: 1px 5px;
  border-radius: 999px;
  background: var(--ds-primary-soft);
  color: var(--ds-on-brand);
  line-height: 1.2;
}
.day-col-badge {
  position: absolute;
  top: 3px;
  right: 4px;
  padding: 1px 4px;
  border-radius: 4px;
  background: var(--ds-surface-2);
  color: var(--ds-ink);
  font-size: calc(var(--tpl-text-caption) - 2px);
  line-height: 1.15;
  font-weight: 700;
}

/* ----- Room Full Slot Indicator ----- */
.slot.slot-room-full {
  background: repeating-linear-gradient(
    135deg,
    transparent,
    transparent 4px,
    rgba(239, 68, 68, 0.07) 4px,
    rgba(239, 68, 68, 0.07) 8px
  );
}
.slot.slot-room-full:hover {
  background: repeating-linear-gradient(
    135deg,
    transparent,
    transparent 4px,
    rgba(239, 68, 68, 0.12) 4px,
    rgba(239, 68, 68, 0.12) 8px
  );
}

/* --- Capacity Badge --- */
.capacity-badge {
  position: absolute;
  top: 2px;
  left: 2px;
  z-index: 5;
  font-size: 9px;
  font-weight: 700;
  line-height: 1;
  padding: 1px 3px;
  border-radius: 4px;
  color: #000;
  border: 1.5px solid rgba(255, 255, 255, 0.9);
  min-width: 18px;
  text-align: center;
  pointer-events: auto;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2);
}
.capacity-badge-compact {
  font-size: 7px;
  font-weight: 700;
  min-width: 14px;
  padding: 0 2px;
  border-radius: 3px;
  border-width: 1px;
  top: 2px;
  left: 2px;
  letter-spacing: -0.3px;
}
/* var(--ds-warning) Step 5：容量徽章讓位 / compact 角標 / :has(.rc-tag) 讓位 全部改 prop 旗標驅動，
   移至 CourseBlockContent.vue（.cbc-badge-* / .cbc-compact / .cbc-has-rc）。 */
.capacity-legend {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  color: var(--text-muted, var(--ds-ink-mute));
  margin-left: 8px;
  flex-wrap: wrap;
}
.capacity-legend-label {
  font-weight: 600;
  color: var(--text-color, var(--ds-ink));
  margin-right: 2px;
}
.capacity-legend-chip {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 26px;
  padding: 2px 4px;
  border-radius: 4px;
  color: var(--ds-canvas);
  font-size: 10px;
  font-weight: 700;
  border: 1.5px solid rgba(255, 255, 255, 0.85);
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.1);
  margin: 0 2px 0 4px;
}
.capacity-legend-chip--ok { background: var(--ds-success, var(--ds-success)); }
.capacity-legend-chip--warn { background: var(--ds-warning, var(--ds-warning)); }
.capacity-legend-chip--full { background: var(--ds-danger, var(--ds-danger)); }
.cross-campus-legend-chip {
  display: inline-block;
  width: 26px;
  height: 16px;
  border: 1px dashed rgba(220, 38, 38, 0.7);
  background: repeating-linear-gradient(
    135deg,
    transparent 0,
    transparent 4px,
    rgba(220, 38, 38, 0.08) 4px,
    rgba(220, 38, 38, 0.08) 8px
  );
  border-radius: 4px;
}
@media (max-width: 768px) {
  .capacity-badge {
    font-size: 8px;
    min-width: 18px;
    padding: 0 2px;
    border-radius: 3px;
    border-width: 1px;
  }
}

/* Responsive for week overview */
@media (max-width: 768px) {
  .week-overview-grid { min-width: 460px; }
  .day-col { min-width: 56px; }
}
@media (max-width: 640px) {
  .course-block { min-height: 44px; }
}
/* Keep a separate count row whenever the calendar is narrow, including beside the desktop sidebar. */
@container calendar-week (max-width: 1024px) {
  .day-col-header { height: 72px; gap: 2px; padding: 3px; }
  .week-overview-grid .col-header-blank { height: 72px; }
  .day-col-badge { position: static; }
  .day-col-today-pill { display: none; }
}
</style>
