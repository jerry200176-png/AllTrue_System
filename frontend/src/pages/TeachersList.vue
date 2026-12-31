<template>
  <main class="teachers-page at-page tw:min-w-0 tw:px-[calc(var(--ds-space-4)-10px)] tw:md:px-0">
    <PageHeader
      title="老師管理"
      class="tw:mb-4"
      data-guide="teachers-header"
    >
      <template #context>
        管理老師資料、分校配置與登入帳號。
        <span class="tw:block tw:tabular-nums">共 {{ teachersLoaded ? teachers.length : '—' }} 位 · 目前列表 {{ teachersLoaded ? filteredTeachers.length : '—' }} 位</span>
      </template>
      <template #actions>
        <div class="tw:grid tw:w-full tw:grid-cols-2 tw:gap-2 tw:md:w-auto">
          <Button type="button" variant="outline" :class="control.page" class="tw:h-auto tw:min-h-12 tw:min-w-0 tw:px-2 tw:whitespace-normal" @click="openBulkModal">批次新增老師</Button>
          <Button id="teacher-create-action" type="button" :class="control.page" class="tw:h-auto tw:min-h-12 tw:min-w-0 tw:px-2 tw:whitespace-normal" @click="openTeacherCreate">新增老師</Button>
        </div>
      </template>
    </PageHeader>

  <Tabs v-model="tab" :unmount-on-hide="true" class="card teachers-card tw:min-w-0 tw:gap-0">
    <TabsList
      loop
      aria-label="老師狀態"
      class="tw:mb-3 tw:grid tw:h-auto tw:w-full tw:grid-cols-3 tw:items-stretch tw:gap-1 tw:rounded-none tw:border-b tw:border-border tw:bg-transparent tw:p-0 tw:sm:flex tw:sm:justify-start"
      @keydown.up.prevent="moveTeacherStatus($event, -1)"
      @keydown.down.prevent="moveTeacherStatus($event, 1)"
    >
      <TabsTrigger
        v-for="status in teacherStatusTabs"
        :key="status.value"
        :value="status.value"
        :data-teacher-status="status.value"
        :class="pageTabs.tab(tab === status.value)"
        class="tw:h-auto tw:min-h-12 tw:min-w-0 tw:flex-wrap tw:rounded-none tw:px-1 tw:text-center tw:whitespace-normal tw:[overflow-wrap:anywhere] tw:sm:flex-none tw:sm:px-4 tw:data-[state=active]:bg-transparent tw:data-[state=active]:shadow-none"
        @click="tab = status.value"
      >
        {{ status.label }}
        <span v-if="status.value === 'pending' && pendingCount > 0" class="badge badge--pending">{{ pendingCount }}</span>
        <span v-if="status.value === 'suspended' && suspendedCount > 0" class="badge badge--suspended">{{ suspendedCount }}</span>
      </TabsTrigger>
    </TabsList>

    <div role="group" aria-label="老師篩選" data-guide="teachers-filters" class="tw:mb-3 tw:grid tw:min-w-0 tw:gap-3 tw:sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
      <div class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
        <label for="teachers-search">搜尋（姓名／電話）</label>
        <input id="teachers-search" v-model="searchQ" type="search" :class="directoryField" @input="debouncedLoad" />
      </div>
      <div class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
        <label for="teachers-subject-filter">科目</label>
        <select id="teachers-subject-filter" v-model="filterSubjectId" :class="directoryField" aria-label="依科目篩選">
          <option value="">全部</option>
          <option v-for="s in displaySubjects" :key="s.id" :value="s.id">{{ s.displayName }}</option>
        </select>
      </div>
    </div>

    <details class="teachers-insights-disclosure">
      <summary>
        <span class="material-symbols-outlined" aria-hidden="true">tune</span>
        <span class="teachers-insights-disclosure__title">快速篩選與統計</span>
        <span class="teachers-insights-disclosure__hint">依老師快速定位，查看目前狀態數量</span>
        <span class="material-symbols-outlined" aria-hidden="true">expand_more</span>
      </summary>
      <div class="teachers-insights-disclosure__body">
        <div v-if="teachers.length > 0" class="tw:min-w-0 tw:rounded-xl tw:border tw:border-border tw:bg-background tw:p-3" role="group" aria-label="快速篩選老師（可多選）">
          <div class="tw:mb-2 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
            <span class="tw:text-tpl-caption tw:font-semibold">老師</span>
            <Button v-if="selectedTeacherIds.length > 0" type="button" variant="ghost" :class="teacherCardAction" @click="selectedTeacherIds = []">全清除</Button>
          </div>
          <div class="tw:flex tw:max-h-48 tw:min-w-0 tw:flex-wrap tw:items-start tw:gap-2 tw:overflow-y-auto tw:p-1">
            <Button
              v-for="t in chipTeacherOptions"
              :key="t.id"
              type="button"
              :variant="selectedTeacherIdSet.has(String(t.id)) ? 'default' : 'outline'"
              :aria-pressed="selectedTeacherIdSet.has(String(t.id))"
              :class="teacherCardAction"
              @click="toggleTeacherChip(t.id)"
            >{{ t.name }}</Button>
          </div>
        </div>

        <StatStrip aria-label="老師狀態摘要" class="tw:md:grid-cols-3">
          <StatItem label="正式老師" :value="activeTeachersCount" tone="success" />
          <StatItem label="待審核" :value="pendingCount" tone="warning" />
          <StatItem label="停用" :value="suspendedCount" class="tw:max-md:col-span-2" />
        </StatStrip>
      </div>
    </details>

    <TabsContent
      v-for="status in teacherStatusTabs"
      :key="status.value"
      :value="status.value"
      :data-teacher-panel="status.value"
      class="tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
    >
      <div v-if="initialTeachersLoading" role="status" aria-live="polite" aria-busy="true" aria-label="老師資料載入中" class="tw:grid tw:gap-2 tw:py-2">
        <Skeleton v-for="row in 4" :key="row" aria-hidden="true" class="tw:h-4 tw:motion-reduce:animate-none" :class="[row === 4 ? 'tw:w-[70%]' : 'tw:w-full', { 'tw:invisible': !revealTeachersSkeleton }]" />
      </div>
      <div v-else-if="!teachers.length && teachersLoadError" class="empty-state teachers-list-state teachers-list-state--error" role="alert">
        <strong>老師清單暫時無法載入</strong>
        <span>{{ teachersLoadError }}</span>
        <button type="button" class="teachers-list-state__action" @click="loadTeachers">重試</button>
      </div>

      <template v-else>
        <div v-if="loading" class="teachers-refresh-state" role="status" aria-live="polite">
          <span class="material-symbols-outlined" aria-hidden="true">sync</span>
          <span>正在更新老師清單…</span>
        </div>
        <div v-else-if="teachersLoadError" class="teachers-refresh-state teachers-refresh-state--error" role="status" aria-live="polite">
          <span class="material-symbols-outlined" aria-hidden="true">cloud_off</span>
          <span>更新失敗，仍顯示上次成功載入的老師資料。</span>
          <button type="button" class="teachers-list-state__action" @click="loadTeachers">重試</button>
        </div>

        <div v-if="filteredTeachers.length === 0 && hasTeacherFilters" class="empty-state teachers-list-state teachers-list-state--filtered-empty">
          <strong>找不到符合條件的老師</strong>
          <span>請調整搜尋或篩選條件，或清除篩選查看全部老師。</span>
          <button type="button" class="teachers-list-state__action" @click="clearTeacherFilters">清除篩選</button>
        </div>
        <div v-else-if="filteredTeachers.length === 0" class="empty-state teachers-list-state teachers-list-state--true-empty">
          <strong>目前沒有老師資料</strong>
          <span>可新增老師或稍後重新整理。</span>
        </div>

        <div
          v-else
          class="teacher-card-grid"
          data-guide="teachers-cards"
        >
      <article
        v-for="teacher in filteredTeachers"
        :key="'tc-' + teacher.id"
        class="teacher-profile-card"
      >
        <header class="tpc-head">
          <div
            class="tpc-avatar"
            :style="{ background: teacherAvatarColor(teacher.id) }"
            aria-hidden="true"
          >
            {{ teacherInitial(teacher) }}
          </div>
          <div class="tpc-head-text">
            <h3 class="tpc-name">
              <span class="tpc-name-text">{{ teacher.username }}</span>
            </h3>
            <p class="tpc-account mono">{{ teacher.account || teacher.email || '—' }}</p>
          </div>
          <span :class="['status-tag', 'tpc-status', teacher.status]">{{ teacherStatusLabel(teacher.status) }}</span>
          <span v-if="teacher.employment_type === 'part_time'" class="status-tag tpc-parttime">兼職</span>
        </header>

        <div class="tpc-body">
          <div class="tpc-row">
            <span class="tpc-label">電話</span>
            <span class="tpc-value">{{ teacher.phone || '—' }}</span>
          </div>
          <div class="tpc-row">
            <span class="tpc-label">主分校</span>
            <span class="tpc-value">{{ getBranchName(teacher.branch_id) }}</span>
          </div>
          <div class="tpc-row tpc-row-tags">
            <span class="tpc-label">跨校</span>
            <div class="tpc-tags">
              <template v-if="getMultiBranchList(teacher).length > 0">
                <span v-for="bName in getMultiBranchList(teacher)" :key="bName" class="branch-tag">{{ bName }}</span>
              </template>
              <span v-else class="no-support">無</span>
            </div>
          </div>
          <div class="tpc-row tpc-row-tags">
            <span class="tpc-label">科目</span>
            <div class="tpc-tags">
              <template v-if="teacherSubjectLabels(teacher).length > 0">
                <span v-for="n in teacherSubjectLabels(teacher)" :key="n" class="branch-tag">{{ n }}</span>
              </template>
              <span v-else class="no-support">—</span>
            </div>
          </div>
          <div class="tpc-row tpc-scope-summary">
            <span class="tpc-label">學段</span>
            <div class="tpc-tags tpc-scope-chips">
              <template v-if="teacherScopeChips(teacher).length > 0">
                <span
                  v-for="chip in teacherScopeChips(teacher)"
                  :key="chip.subjectId + chip.levelKey"
                  class="scope-chip"
                  :style="scopeSubjectStyle(chip.subjectId)"
                >{{ chip.subject }}・{{ chip.label }}</span>
              </template>
              <span v-else class="no-support">未設定</span>
            </div>
          </div>
          <div class="tpc-row tpc-rfid-block">
            <span class="tpc-label">RFID</span>
            <div class="tpc-rfid-inner">
              <div v-if="teacher.rfid_by_branch && Object.keys(teacher.rfid_by_branch).length" class="rfid-multi-cell">
                <div v-for="(v, bid) in teacher.rfid_by_branch" :key="'crfid-' + teacher.id + '-' + bid" class="rfid-line">
                  <span class="rfid-branch-mini">{{ getBranchName(Number(bid)).split('(')[0].trim() }}</span>
                  <span class="rfid-tag">{{ v }}</span>
                </div>
              </div>
              <template v-else>
                <span v-if="teacher.rfid" class="rfid-tag">{{ teacher.rfid }}</span>
                <span v-else class="no-support">—</span>
              </template>
              <Button v-if="teacher.status !== 'suspended' || teacherHasCardHere(teacher)"
                type="button" variant="outline" :class="teacherCardAction" class="tw:self-start"
                :disabled="managementBlocked(teacher) || !teacherRosterReady"
                :aria-describedby="managementBlocked(teacher) ? `teacher-management-${teacher.id}` : undefined"
                @click="editTeacher(teacher, $event, true)">
                {{ teacher.status === 'suspended' ? '退卡' : teacherHasCardHere(teacher) ? '重新綁定' : '綁定' }}
              </Button>
            </div>
          </div>
          <div class="tpc-row">
            <span class="tpc-label">臨時密碼</span>
            <span class="tpc-value mono tpc-temp-pw">{{ temporaryPasswords[teacher.id] || '重設後顯示' }}</span>
          </div>
        </div>

        <footer class="tpc-actions">
          <span v-if="managementBlocked(teacher)" :id="`teacher-management-${teacher.id}`" class="tpc-management-note">此帳號具主任權限，請由超級管理員處理</span>
          <Button type="button" variant="outline" :class="teacherCardAction" :disabled="managementBlocked(teacher)" :aria-describedby="managementBlocked(teacher) ? `teacher-management-${teacher.id}` : undefined" @click="editTeacher(teacher, $event)">編輯</Button>
          <Button type="button" variant="outline" :class="teacherCardAction" :disabled="managementBlocked(teacher)" :aria-describedby="managementBlocked(teacher) ? `teacher-management-${teacher.id}` : undefined" @click="resetTeacherPassword(teacher)">重設密碼</Button>
          <Button v-if="teacher.status === 'pending'" type="button" :class="teacherCardAction" :disabled="!teacherRosterReady || approvableCampusIds(teacher).some(cid => isCampusLinkPending(teacher.id, cid))" @click="approveTeacher(teacher)">核准</Button>
          <template v-for="cid in approvableCampusIds(teacher)" :key="'link-' + teacher.id + '-' + cid">
            <Button v-if="teacher.status !== 'pending'" type="button" class="tpc-link-approve" :class="teacherCardAction" :disabled="campusLinkUnavailable(teacher.id, cid)" @click="decideCampusLink(teacher, cid, 'approve', $event)">核准加入{{ shortBranchName(cid) }}</Button>
            <Button type="button" variant="outline" class="tpc-link-reject" :class="teacherCardAction" :disabled="campusLinkUnavailable(teacher.id, cid)" @click="decideCampusLink(teacher, cid, 'reject', $event)">拒絕加入{{ shortBranchName(cid) }}</Button>
          </template>
          <Button type="button" variant="ghost" :class="teacherCardAction" @click="navigateToSchedule(teacher.id, 'course-mgmt')">課程</Button>
          <Button type="button" variant="ghost" :class="teacherCardAction" @click="navigateToSchedule(teacher.id, 'calendar')">日曆</Button>
          <Button
            type="button"
            variant="outline"
            :class="teacherCardAction"
            class="tw:border-destructive/30 tw:text-[var(--ds-danger-text)] tw:hover:text-[var(--ds-danger-text)]"
            :disabled="managementBlocked(teacher)"
            :aria-describedby="managementBlocked(teacher) ? `teacher-management-${teacher.id}` : undefined"
            @click="deleteTeacher(teacher)"
          >刪除</Button>
        </footer>
      </article>
      </div>
      </template>
    </TabsContent>
  </Tabs>


    <Dialog :open="showModal || showAddModal" @update:open="open => { if (!open && !formSaving) closeModal(); }">
      <DialogContent
        :show-close-button="false"
        class="teacher-editor tw:max-h-[calc(100dvh-2rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0"
        @interact-outside.prevent
        @close-auto-focus="restoreTeacherFormTrigger"
      >
        <DialogHeader class="tw:px-5 tw:pt-4 tw:pb-3">
          <DialogTitle class="tw:text-tpl-unit">{{ isEditing ? '編輯老師' : '新增老師' }}</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption">
            {{ cardOnly ? `${form.username} · 打卡卡片` : '設定登入資料、可授課科目與分校。' }}
          </DialogDescription>
        </DialogHeader>
        <form id="teacher-editor-form" class="tw:min-h-0 tw:min-w-0 tw:overflow-y-auto tw:px-5 tw:pb-4" @submit.prevent="submitForm">
          <fieldset :disabled="formSaving" class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0">
            <template v-if="!cardOnly">
            <div class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-account">登入帳號</label>
              <input class="tw:text-tpl-body" id="teacher-editor-account" v-model="form.account" type="text" :placeholder="isEditing ? '請輸入登入帳號' : '例如：teacher001'" />
            </div>

            <div v-if="!isEditing" class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-password">密碼</label>
              <input class="tw:text-tpl-body" id="teacher-editor-password" v-model="form.password" type="text" placeholder="至少 8 個字元" />
            </div>

            <div class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-name">姓名</label>
              <input class="tw:text-tpl-body" id="teacher-editor-name" v-model="form.username" />
            </div>

            <div class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-phone">電話</label>
              <input class="tw:text-tpl-body" id="teacher-editor-phone" v-model="form.phone" type="text" placeholder="選填" />
            </div>
            <div class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-line">Line ID</label>
              <input class="tw:text-tpl-body" id="teacher-editor-line" v-model="form.line_id" type="text" placeholder="選填" />
            </div>
            <div class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-campus">主分校</label>
              <select class="tw:text-tpl-body" id="teacher-editor-campus" v-model="form.branch_id">
                 <option v-for="b in formBranchOptions" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
            </div>

            <div class="form-group">
               <label class="tw:text-tpl-caption">跨校支援 (Multi-Branch Access)</label>
               <p class="hint tw:text-tpl-caption">可勾選「除主分校以外」的其他分校，主分校不需重複勾選。</p>
               <div class="branch-chip-group">
                 <label
                   v-for="b in formBranchOptions"
                   :key="'multi-'+b.id"
                   :class="['branch-chip', { selected: form.multi_branches.includes(b.id), disabled: form.branch_id === b.id }]"
                 >
                   <input type="checkbox" :value="b.id" v-model="form.multi_branches" class="tw:sr-only" :disabled="form.branch_id === b.id" />
                   <span class="chip-check" aria-hidden="true">{{ form.multi_branches.includes(b.id) ? '✓' : (form.branch_id === b.id ? '主' : '') }}</span>
                   {{ b.name.split('(')[0].trim() }}{{ form.branch_id === b.id ? '（主分校）' : '' }}
                 </label>
               </div>
            </div>

            </template>

            <div v-if="isEditing" class="form-group">
              <label class="tw:text-tpl-caption">打卡卡片（依分校）</label>
              <p class="hint tw:text-tpl-caption">{{ form.status === 'suspended'
                ? '核對分校與卡號，點「解除綁定」再儲存。退卡後請在新老師名下重新刷卡綁定。'
                : '在該分校刷卡，五分鐘內點「讀取暫存」。核對卡號後再儲存。' }}</p>
              <div v-for="bid in cardCampusIds" :key="'form-rfid-' + bid" class="rfid-branch-block" role="group" :aria-label="shortBranchName(bid)">
                <div class="rfid-branch-title">{{ getBranchName(bid).split('(')[0].trim() }}</div>
                <div class="rfid-bind-row">
                  <input
                    class="tw:text-tpl-body"
                    v-model="form.rfid_by_branch[String(bid)]"
                    :aria-label="`${getBranchName(bid).split('(')[0].trim()} RFID 卡片`"
                    readonly
                    :placeholder="cardChanges[String(bid)] === '' ? '儲存後解除綁定' : form.status === 'suspended' ? '未顯示卡號' : '刷卡後點「讀取暫存」'"
                  />
                  <button v-if="form.status !== 'suspended'" type="button" class="small" @click="bindRfidFromTempForCampus(bid)">
                    {{ form.rfid_by_branch[String(bid)] ? '重新讀取' : '讀取暫存' }}
                  </button>
                  <!-- in-app #381: clear the card for this campus; saving the form releases it (backend writes NULL). -->
                  <button
                    v-if="form.rfid_by_branch[String(bid)]"
                    type="button"
                    class="small ghost"
                    @click="unbindRfidForCampus(bid)"
                  >解除綁定</button>
                </div>
              </div>
              <p v-if="cardCampusIds.length === 0" class="hint tw:text-tpl-caption">{{ cardOnly ? '請先確認老師所屬的分校。' : '請先選擇主分校（必要時加選跨校支援）。' }}</p>
            </div>

            <p v-else class="tw:text-tpl-body">儲存後，在老師名下點「綁定」配發打卡卡片。</p>

            <template v-if="!cardOnly">
            <div class="form-group">
              <label class="tw:text-tpl-caption">可授課科目</label>
              <div class="branch-chip-group">
                <label
                  v-for="s in displaySubjects"
                  :key="'subj-'+s.id"
                  :class="['branch-chip', { selected: form.subject_ids.includes(s.id) }]"
                >
                  <input type="checkbox" :value="s.id" v-model="form.subject_ids" class="tw:sr-only" @change="formSubjectSelectionChanged = true" />
                  <span class="chip-check" aria-hidden="true">{{ form.subject_ids.includes(s.id) ? '✓' : '' }}</span>
                  {{ s.displayName }}
                </label>
              </div>
              <p v-if="subjects.length === 0" class="hint tw:text-tpl-caption">目前沒有可選科目，請先確認科目資料已建立。</p>
            </div>

            <div v-if="selectedSubjectsForForm.length > 0" class="form-group">
              <label class="tw:text-tpl-caption">授課學段（依科目勾選國小／國中／高中）</label>
              <p class="hint tw:text-tpl-caption">與「帳號設定」內邏輯相同；影響排課／入班時的學段檢核（<code>teacher_subject_levels</code>）。</p>
              <div class="scope-table-wrap">
                <table class="scope-table">
                  <thead>
                    <tr>
                      <th scope="col">科目</th>
                      <th v-for="lv in LEVEL_OPTIONS" :key="'hdr-' + lv.value" scope="col">{{ lv.label }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="subject in selectedSubjectsForForm" :key="'scope-' + subject.id">
                      <th scope="row">{{ subject.displayName }}</th>
                      <td v-for="lv in LEVEL_OPTIONS" :key="'scope-' + subject.id + '-' + lv.value">
                      <label class="teacher-scope-choice">
                        <input
                          type="checkbox"
                          :aria-label="`${subject.displayName} ${lv.label}`"
                          :checked="hasScope(subject.id, lv.value)"
                          @change="toggleScope(subject.id, lv.value)"
                        />
                      </label>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>

            <div class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-employment">聘用類型</label>
              <select class="tw:text-tpl-body" id="teacher-editor-employment" v-model="form.employment_type">
                <option value="full_time">正職</option>
                <option value="part_time">兼職</option>
              </select>
            </div>

            <div class="form-group">
              <label class="tw:text-tpl-caption" for="teacher-editor-status">狀態</label>
              <select class="tw:text-tpl-body" id="teacher-editor-status" v-model="form.status">
                  <option value="active">在職</option>
                  <option value="pending">待審核</option>
                  <option value="suspended">停用</option>
              </select>
            </div>

            </template>
          </fieldset>
        </form>
        <DialogFooter class="tw:flex-row tw:flex-wrap tw:justify-end tw:gap-2 tw:border-t tw:border-border tw:p-4">
          <Alert v-if="formError" tone="danger" class="tw:min-w-0 tw:text-tpl-caption tw:[overflow-wrap:anywhere]">{{ formError }}</Alert>
          <Button type="button" variant="outline" :class="control.row" :disabled="formSaving" @click="closeModal">取消</Button>
          <Button type="submit" form="teacher-editor-form" :class="control.row" :disabled="formSaving || (cardOnly && !hasCardChanges)" :aria-busy="formSaving">{{ formSaving ? '儲存中…' : '儲存' }}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog :open="showBulkModal" @update:open="open => { if (!open && !bulkSubmitting) closeBulkModal(); }">
      <DialogContent
        :show-close-button="false"
        class="teacher-editor tw:max-h-[calc(100dvh-2rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0 tw:sm:max-w-[calc(100%-2rem)] tw:lg:max-w-[920px]"
        @interact-outside.prevent
        @close-auto-focus="restoreTeacherFormTrigger"
      >
        <DialogHeader class="tw:px-5 tw:pt-4 tw:pb-3">
          <DialogTitle class="tw:text-tpl-unit">批次新增老師</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption">貼上資料或 CSV。帳號和姓名必填，主分校可在下方設定。</DialogDescription>
        </DialogHeader>
        <div class="tw:min-h-0 tw:min-w-0 tw:space-y-3 tw:overflow-y-auto tw:px-5 tw:pb-4">
          <fieldset :disabled="bulkSubmitting" class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0">
            <div class="bulk-row">
              <div class="form-group">
                <label for="teacher-bulk-campus">預設主分校</label>
                <select id="teacher-bulk-campus" v-model="bulkDefaultBranchId">
                  <option v-for="b in formBranchOptions" :key="'bulk-default-'+b.id" :value="b.id">{{ b.name }}</option>
                </select>
              </div>
              <div class="form-group">
                <label for="teacher-bulk-status">預設狀態</label>
                <select id="teacher-bulk-status" v-model="bulkDefaultStatus">
                  <option value="active">在職</option>
                  <option value="pending">待審核</option>
                </select>
              </div>
            </div>

            <div class="form-group">
              <label for="teacher-bulk-input">批次資料</label>
              <textarea
                id="teacher-bulk-input"
                v-model="bulkInputText"
                rows="10"
                class="tw:text-tpl-body"
                aria-describedby="teacher-bulk-hint"
                placeholder="帳號,姓名,電話,主分校,可授科目,兼職分校,LINE,狀態&#10;teacher001,王老師,0912345678,大安,數學|英文,板橋,line001,在職"
              />
              <div id="teacher-bulk-hint" class="hint">可填帳號、姓名、電話、主分校、可授科目、兼職分校、LINE 和狀態。科目可填名稱或編號，兼職分校可用｜、逗號或分號分隔。</div>
            </div>
          </fieldset>

          <div v-if="bulkParseSummary.rowCount > 0" class="bulk-preview">
            <div class="bulk-preview-title">預覽 {{ bulkParseSummary.rowCount }} 筆</div>
            <ul role="list" aria-label="批次新增預覽" class="tw:m-0 tw:list-none tw:space-y-2 tw:p-0 tw:md:hidden">
              <li v-for="item in bulkParseSummary.previewRows" :key="item.row" :class="bulkCard">
                <p class="tw:font-semibold">第 {{ item.row }} 筆 · {{ item.name || '—' }}</p>
                <dl :class="bulkFacts">
                  <dt>帳號</dt><dd>{{ item.account || '—' }}</dd>
                  <dt>主分校</dt><dd>{{ getBranchName(item.branch_id) }}</dd>
                  <dt>科目</dt><dd>{{ item.subject_ids.length > 0 ? item.subject_ids.join(',') : '—' }}</dd>
                </dl>
              </li>
            </ul>
            <table class="teacher-table compact tw:hidden tw:md:table">
              <thead>
                <tr>
                  <th>#</th>
                  <th>帳號</th>
                  <th>姓名</th>
                  <th>主分校</th>
                  <th>科目</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in bulkParseSummary.previewRows" :key="'bulk-preview-'+item.row">
                  <td>{{ item.row }}</td>
                  <td>{{ item.account || '—' }}</td>
                  <td>{{ item.name || '—' }}</td>
                  <td>{{ getBranchName(item.branch_id) }}</td>
                  <td>{{ item.subject_ids.length > 0 ? item.subject_ids.join(',') : '—' }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <Alert v-if="bulkParseSummary.errors.length > 0" tone="warning" class="tw:[overflow-wrap:anywhere]">
            <div v-for="(msg, idx) in bulkParseSummary.errors.slice(0, 5)" :key="'bulk-parse-err-'+idx">{{ msg }}</div>
          </Alert>

          <Alert v-if="bulkError" tone="danger" class="tw:[overflow-wrap:anywhere]">{{ bulkError }}</Alert>

          <div v-if="bulkResult" class="bulk-result">
            <div class="bulk-result-header">
              <strong>結果：{{ bulkResult.summary?.created || 0 }} 成功 / {{ bulkResult.summary?.failed || 0 }} 失敗</strong>
              <div class="bulk-result-actions">
                <Button type="button" variant="outline" :class="control.row" @click="copyBulkCredentials" :disabled="!bulkResult.created?.length">複製帳密</Button>
                <Button type="button" variant="outline" :class="control.row" @click="downloadBulkCredentialsCsv" :disabled="!bulkResult.created?.length">下載 CSV</Button>
                <Button type="button" variant="ghost" :class="control.row" @click="refillBulkWithFailedRows" :disabled="!bulkResult.failed?.length">僅保留失敗筆</Button>
              </div>
            </div>

            <p v-if="bulkResult.created?.length" class="tw:my-2 tw:text-tpl-caption tw:text-tpl-secondary">請立即下載或複製初始密碼。</p>
            <ul v-if="bulkResult.created?.length" role="list" aria-label="成功建立的老師" class="tw:my-2 tw:list-none tw:space-y-2 tw:p-0 tw:md:hidden">
              <li v-for="item in bulkResult.created" :key="item.row" :class="bulkCard">
                <p class="tw:font-semibold">第 {{ item.row }} 筆 · {{ item.name || '—' }}</p>
                <dl :class="bulkFacts">
                  <dt>帳號</dt><dd>{{ item.account }}</dd>
                  <dt>初始密碼</dt><dd class="mono">{{ item.initial_password }}</dd>
                  <dt>主分校</dt><dd>{{ getBranchName(item.branch_id) }}</dd>
                </dl>
              </li>
            </ul>
            <table v-if="bulkResult.created?.length" class="teacher-table compact tw:hidden tw:md:table">
              <thead>
                <tr>
                  <th>#</th>
                  <th>帳號</th>
                  <th>姓名</th>
                  <th>初始密碼</th>
                  <th>主分校</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in bulkResult.created" :key="'bulk-created-'+item.row">
                  <td>{{ item.row }}</td>
                  <td>{{ item.account }}</td>
                  <td>{{ item.name || '—' }}</td>
                  <td class="mono">{{ item.initial_password }}</td>
                  <td>{{ getBranchName(item.branch_id) }}</td>
                </tr>
              </tbody>
            </table>

            <ul v-if="bulkResult.failed?.length" role="list" aria-label="建立失敗的老師" class="tw:my-2 tw:list-none tw:space-y-2 tw:p-0 tw:md:hidden">
              <li v-for="item in bulkResult.failed" :key="item.row" :class="bulkCard">
                <p class="tw:font-semibold">第 {{ item.row }} 筆 · {{ item.account || '—' }}</p>
                <p>{{ item.error || '建立失敗' }}</p>
              </li>
            </ul>
            <table v-if="bulkResult.failed?.length" class="teacher-table compact tw:hidden tw:md:table">
              <thead>
                <tr>
                  <th>#</th>
                  <th>帳號</th>
                  <th>錯誤</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in bulkResult.failed" :key="'bulk-failed-'+item.row">
                  <td>{{ item.row }}</td>
                  <td>{{ item.account || '—' }}</td>
                  <td>{{ item.error || '建立失敗' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <DialogFooter class="tw:flex-row tw:flex-wrap tw:justify-end tw:gap-2 tw:border-t tw:border-border tw:p-4">
          <Button type="button" variant="outline" :class="control.row" :disabled="bulkSubmitting" @click="closeBulkModal">關閉</Button>
          <Button type="button" :class="control.row" :disabled="bulkSubmitting" :aria-busy="bulkSubmitting" @click="submitBulkTeachers">
            {{ bulkSubmitting ? '送出中…' : '送出批次建立' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <AlertDialog :open="Boolean(linkDecision)" @update:open="open => { if (!open) closeLinkDecision(); }">
      <AlertDialogContent
        class="tw:max-h-[calc(100dvh-2rem)] tw:auto-rows-max tw:overflow-y-auto"
        @close-auto-focus="event => restoreTeacherFormTrigger(event, `[data-teacher-status='${tab}']`)"
      >
        <AlertDialogHeader>
          <AlertDialogTitle class="tw:text-tpl-unit">{{ linkDecision?.action === 'approve' ? '核准加入分校' : '拒絕加入分校' }}</AlertDialogTitle>
          <AlertDialogDescription class="tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ linkDecisionText }}</AlertDialogDescription>
        </AlertDialogHeader>
        <Alert v-if="linkDecisionError" tone="danger" class="tw:[overflow-wrap:anywhere]">{{ linkDecisionError }}</Alert>
        <AlertDialogFooter>
          <AlertDialogCancel :class="control.row" :disabled="linkDecisionSaving">取消</AlertDialogCancel>
          <Button
            type="button"
            :variant="linkDecision?.action === 'approve' ? 'default' : 'destructive'"
            :class="control.row"
            :disabled="linkDecisionSaving"
            :aria-busy="linkDecisionSaving || undefined"
            data-testid="teacher-campus-confirm"
            @click="submitLinkDecision"
          >{{ linkDecision?.action === 'approve' ? '核准' : '拒絕' }}</Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </main>
</template>

<script>
import { shallowReactive, shallowRef } from 'vue';

// A decision can finish after the directory is unmounted and opened again.
const pendingCampusLinks = shallowReactive(new Set());
const campusLinkResults = shallowRef([]);

const campusLinkKey = (teacherId, campusId) => `${teacherId}:${campusId}`;
const isCampusLinkPending = (teacherId, campusId) => pendingCampusLinks.has(campusLinkKey(teacherId, campusId));
</script>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { ref, onMounted, onBeforeUnmount, computed, watch } from 'vue';
import { supabase } from '../supabase';
import { branches as BRANCHES, getBranchName as _getBranchName } from '../lib/useBranches';
import { Alert } from '../components/ui/alert';
import {
  AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
  AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '../components/ui/alert-dialog';
import { Button } from '../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../components/ui/dialog';
import { PageHeader, StatItem, StatStrip, control, pageTabs } from '../components/ui/page';
import { Skeleton } from '../components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../components/ui/tabs';
import { isCurrentListRequest, shouldShowInitialListSkeleton } from '../lib/listRefreshState.js';
import { formatSubjectOptions } from '../lib/subjectLabels.js';
import { useToast } from '../composables/useToast';
import { useDelayedLoading } from '../composables/useDelayedLoading';

const API_BASE = (import.meta.env.VITE_API_BASE || '/api') + '/v1';
const toast = useToast();
const directoryField = 'tw:block tw:min-h-11 tw:min-w-0 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2.5 tw:text-tpl-body tw:font-normal tw:text-foreground tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const teacherCardAction = `${control.row} tw:h-auto tw:min-h-11 tw:min-w-11 tw:max-w-full tw:whitespace-normal tw:py-2 tw:[overflow-wrap:anywhere]`;
const bulkCard = 'tw:rounded-md tw:border tw:border-border tw:bg-background tw:p-3 tw:text-tpl-body tw:[overflow-wrap:anywhere]';
const bulkFacts = 'tw:mt-1 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-2 tw:gap-y-1 tw:text-tpl-caption';
const teacherStatusTabs = [
  { value: 'active', label: '正式老師' },
  { value: 'pending', label: '待審核' },
  { value: 'suspended', label: '停用' },
];

const props = defineProps({ branchId: [String, Number] });
const emit = defineEmits(['navigate-to-schedule']);

const teachers = ref([]);
const subjects = ref([]);
const allBranchOptions = ref([]);
const loading = ref(false);
const teachersLoaded = ref(false);
const teachersLoadError = ref('');
const confirmedTeacherCampus = ref(null);
const teacherRosterReady = computed(() => teachersLoaded.value && !loading.value && !teachersLoadError.value
  && confirmedTeacherCampus.value === props.branchId);
const initialTeachersLoading = computed(() => shouldShowInitialListSkeleton(loading.value, teachers.value) && !teachersLoaded.value);
const revealTeachersSkeleton = useDelayedLoading(initialTeachersLoading, { minVisible: 0 });
const showAddModal = ref(false);
const formSaving = ref(false);
const formSubjectSelectionChanged = ref(false);
const teacherFormTrigger = ref(null);
const showBulkModal = ref(false);
const editingId = ref(null);
const tab = ref('active');
function moveTeacherStatus(event, offset) {
  const index = teacherStatusTabs.findIndex(status => status.value === tab.value);
  const next = teacherStatusTabs[(index + offset + teacherStatusTabs.length) % teacherStatusTabs.length];
  event.currentTarget.querySelector(`[data-teacher-status='${next.value}']`)?.focus();
}
const searchQ = ref('');
const filterSubjectId = ref('');
const selectedTeacherIds = ref([]);
const selectedTeacherIdSet = computed(() => new Set(selectedTeacherIds.value.map(String)));

const chipTeacherOptions = computed(() =>
  teachers.value
    .filter(t => t.status === 'active')
    .map(t => ({ id: t.id, name: t.username || t.name || `#${t.id}` }))
    .sort((a, b) => a.name.localeCompare(b.name))
);

/** API 仍用 active/pending/suspended；畫面顯示中文 */
function teacherStatusLabel(status) {
  const s = String(status || '').toLowerCase();
  if (s === 'active') return '在職';
  if (s === 'pending') return '待審核';
  if (s === 'suspended') return '停用';
  return status ? String(status) : '—';
}

function toggleTeacherChip(teacherId) {
  const tid = String(teacherId);
  const idx = selectedTeacherIds.value.findIndex(id => String(id) === tid);
  if (idx >= 0) {
    selectedTeacherIds.value.splice(idx, 1);
  } else {
    selectedTeacherIds.value.push(teacherId);
  }
}


// 老師頭像識別色板：每位老師依 id 取一色作辨識（如 GitHub/Slack 頭像）。屬「功能性
// 多態識別色」，設計系統 token 不足以表達（TD-064）；刻意保留 raw hex，不套單一主色
// 否則所有頭像同色失去辨識。非裝飾、非狀態，故不受 §7「≤2 accent」限制。
const TEACHER_AVATAR_PALETTE = [
  '#1565C0', '#6A1B9A', '#00838F', '#2E7D32', '#C62828', '#EF6C00', '#5D4037', '#37474F',
  '#00695C', '#4527A0', '#AD1457', '#283593',
];

function teacherAvatarColor(teacherId) {
  const n = Math.abs(Number(teacherId) || 0);
  return TEACHER_AVATAR_PALETTE[n % TEACHER_AVATAR_PALETTE.length];
}

function teacherInitial(teacher) {
  const name = String(teacher?.username || teacher?.account || '?').trim();
  return name ? name.charAt(0) : '?';
}

const formBranchOptions = computed(() => {
  if (allBranchOptions.value.length > 0) return allBranchOptions.value;
  return BRANCHES.value || [];
});

function resolveDefaultFormBranchId() {
  if (props.branchId != null && props.branchId !== '') return Number(props.branchId);
  return formBranchOptions.value.length > 0 ? formBranchOptions.value[0].id : null;
}

const LEVEL_OPTIONS = [
  { value: 'elementary', label: '國小' },
  { value: 'junior', label: '國中' },
  { value: 'high', label: '高中' },
];
const LEVEL_LABEL_LOOKUP = { elementary: '國小', junior: '國中', high: '高中' };

const form = ref({
  username: '',
  account: '',
  password: 'teacher123',
  phone: '',
  line_id: '',
  branch_id: resolveDefaultFormBranchId(),
  multi_branches: [],
  subject_ids: [],
  subject_level_scopes: [],
  status: 'active',
  rfid_by_branch: {}
});

const displaySubjects = computed(() =>
  formatSubjectOptions(subjects.value, formBranchOptions.value)
);

const selectedSubjectsForForm = computed(() =>
  displaySubjects.value.filter((s) => (form.value.subject_ids || []).map(Number).includes(Number(s.id)))
);

function hasScope(subjectId, level) {
  return (form.value.subject_level_scopes || []).some(
    (s) => Number(s.subject_id) === Number(subjectId) && s.level === level
  );
}

function toggleScope(subjectId, level) {
  formSubjectSelectionChanged.value = true;
  const next = [...(form.value.subject_level_scopes || [])];
  const idx = next.findIndex(
    (s) => Number(s.subject_id) === Number(subjectId) && s.level === level
  );
  if (idx >= 0) {
    next.splice(idx, 1);
  } else {
    next.push({ subject_id: Number(subjectId), level });
  }
  form.value.subject_level_scopes = next;
}

function subjectNameByIdForDisplay(sid) {
  const found = subjects.value.find((s) => Number(s.id) === Number(sid));
  return found?.name || `科目#${sid}`;
}

// 科目範圍 chip 為分類標籤（非狀態）→ 依設計系統用中性 token chip，去 8 色 rainbow
// （§6/§7）。文字本身已標示科目＋學制，毋須色彩編碼。
function scopeSubjectStyle() {
  return {
    background: 'var(--ds-canvas-soft)',
    color: 'var(--ds-ink-mute)',
    border: '1px solid var(--ds-hairline)',
  };
}

function teacherScopeChips(teacher) {
  const scopes = teacher?.subject_level_scopes;
  if (!Array.isArray(scopes) || scopes.length === 0) return [];
  return scopes
    .filter((s) => Number.isFinite(Number(s.subject_id)) && Number(s.subject_id) > 0 && LEVEL_LABEL_LOOKUP[s.level])
    .map((s) => ({
      subjectId: Number(s.subject_id),
      subject: subjectNameByIdForDisplay(Number(s.subject_id)),
      label: LEVEL_LABEL_LOOKUP[s.level],
      levelKey: s.level,
    }));
}

function teacherScopeSummary(teacher) {
  const scopes = teacher?.subject_level_scopes;
  if (!Array.isArray(scopes) || scopes.length === 0) {
    return '未設定';
  }
  const bySubject = new Map();
  scopes.forEach((s) => {
    const id = Number(s.subject_id);
    if (!Number.isFinite(id) || id <= 0) return;
    const lv = LEVEL_LABEL_LOOKUP[s.level] || s.level;
    if (!bySubject.has(id)) bySubject.set(id, new Set());
    bySubject.get(id).add(lv);
  });
  if (bySubject.size === 0) return '未設定';
  const parts = [];
  bySubject.forEach((set, sid) => {
    parts.push(`${subjectNameByIdForDisplay(sid)}（${[...set].join('、')}）`);
  });
  return parts.join('；');
}

function normalizedSubjectLevelScopesForSubmit() {
  const allowed = new Set((form.value.subject_ids || []).map(Number));
  return (form.value.subject_level_scopes || [])
    .filter((s) => allowed.has(Number(s.subject_id)))
    .map((s) => ({ subject_id: Number(s.subject_id), level: String(s.level) }))
    .filter((s) => Number.isFinite(s.subject_id) && s.subject_id > 0 && ['elementary', 'junior', 'high'].includes(s.level));
}

watch(
  () => [...(form.value.subject_ids || [])],
  () => {
    const allowed = new Set((form.value.subject_ids || []).map(Number));
    form.value.subject_level_scopes = (form.value.subject_level_scopes || []).filter((s) =>
      allowed.has(Number(s.subject_id)));
  }
);

const formTeacherCampusIds = computed(() => {
  const main = form.value.branch_id != null ? Number(form.value.branch_id) : null;
  const ids = new Set();
  if (Number.isFinite(main) && main > 0) ids.add(main);
  (form.value.multi_branches || []).forEach((b) => {
    const n = Number(b);
    if (Number.isFinite(n) && n > 0) ids.add(n);
  });
  return Array.from(ids).sort((a, b) => a - b);
});

function teacherHasCardHere(teacher) {
  const campusId = Number(props.branchId);
  const cards = teacher?.rfid_by_branch;
  if (cards && typeof cards === 'object') {
    return campusId > 0 ? Boolean(cards[campusId]) : Object.values(cards).some(Boolean);
  }
  return Boolean(teacher?.rfid && (!campusId || Number(teacher.branch_id) === campusId));
}

// The campus map is authoritative. Only send intentional edits, never blank
// placeholders for a hidden card or a copy of another campus's display value.
const cardOnly = ref(false);
const originalCards = ref({});
const cardCampusIds = computed(() => cardOnly.value && Number(props.branchId) > 0
  ? formTeacherCampusIds.value.filter((id) => id === Number(props.branchId))
  : formTeacherCampusIds.value);
const cardChanges = computed(() => {
  const changes = {};
  for (const bid of cardCampusIds.value) {
    const next = String(form.value.rfid_by_branch[bid] ?? '').trim();
    if (next !== (originalCards.value[bid] || '')) changes[bid] = next;
  }
  return changes;
});
const hasCardChanges = computed(() => Object.keys(cardChanges.value).length > 0);
const formError = ref('');
const isEditing = computed(() => !!editingId.value);
const showModal = computed(() => !!editingId.value);

const bulkDefaultBranchId = ref(resolveDefaultFormBranchId());
const bulkDefaultStatus = ref('active');
const bulkInputText = ref('');
const bulkError = ref('');
const bulkSubmitting = ref(false);
const bulkResult = ref(null);
const bulkLastSubmittedRows = ref([]);
const temporaryPasswords = ref({});

const SUBJECT_CATEGORY_CONFIG = [
  { key: 'chinese', label: '國文', aliases: ['chinese', '國文'] },
  { key: 'english', label: '英文', aliases: ['english', '英文'] },
  { key: 'math', label: '數學', aliases: ['math', 'mathematics', '數學'] },
  { key: 'science', label: '自然', aliases: ['science', 'physics', 'chemistry', 'biology', '自然', '物理', '化學', '生物'] },
  { key: 'social', label: '社會', aliases: ['social', 'history', 'geography', 'civics', '社會', '歷史', '地理', '公民'] }
];
const SUBJECT_ALIAS_TO_KEY = (() => {
  const map = new Map();
  SUBJECT_CATEGORY_CONFIG.forEach((item) => {
    item.aliases.forEach((alias) => map.set(normalizeSubjectText(alias), item.key));
  });
  return map;
})();
const subjectIdToKey = ref({});
const subjectKeyToId = ref({});

function normalizeSubjectText(text) {
  return String(text || '')
    .trim()
    .toLowerCase()
    .replace(/\s+/g, '')
    .replace(/[()_\-]/g, '');
}

function resolveSubjectKey(name) {
  return SUBJECT_ALIAS_TO_KEY.get(normalizeSubjectText(name)) || null;
}

function teacherSubjectKeys(teacher) {
  const keys = new Set();
  (teacher?.subject_ids || []).forEach((sid) => {
    const key = subjectIdToKey.value[Number(sid)];
    if (key) keys.add(key);
  });
  (teacher?.subject_names || []).forEach((name) => {
    const key = resolveSubjectKey(name);
    if (key) keys.add(key);
  });
  return Array.from(keys);
}

function teacherSubjectLabels(teacher) {
  const ids = (teacher?.subject_ids || []).map(Number).filter((n) => Number.isFinite(n) && n > 0);
  const labels = ids
    .map((id) => subjects.value.find((s) => Number(s.id) === id)?.name || null)
    .filter(Boolean);
  if (labels.length > 0) return [...new Set(labels)];
  // fallback: raw subject_names when IDs not yet resolved
  return [...new Set((teacher?.subject_names || []).map((n) => String(n || '').trim()).filter(Boolean))];
}

function normalizeTeacherSubjectIds(teacher) {
  const keys = new Set(teacherSubjectKeys(teacher));
  return Array.from(keys)
    .map((key) => subjectKeyToId.value[key])
    .filter((id) => Number.isFinite(id));
}

const BULK_FIELD_ORDER = ['account', 'name', 'phone', 'branch_id', 'subject_ids', 'multi_branches', 'line_id', 'status'];
const BULK_HEADER_ALIASES = {
  account: ['account', 'login', 'loginname', 'email', '帳號', '登入帳號'],
  name: ['name', 'username', '姓名', '老師姓名'],
  phone: ['phone', 'mobile', '電話', '手機'],
  branch_id: ['branch', 'branchid', 'branch_id', 'campus', 'campusid', '主分校', '分校'],
  subject_ids: ['subject', 'subjects', 'subjectid', 'subject_ids', '科目', '可授課科目', '可授科目'],
  multi_branches: ['multibranches', 'multi_branches', '跨校', '跨校支援', '支援分校', '兼職分校'],
  line_id: ['line', 'lineid', 'line_id', 'line帳號', 'lineid帳號'],
  status: ['status', '狀態', '在職', '待審核', '停用'],
};

function normalizeHeaderToken(value) {
  return String(value || '')
    .trim()
    .toLowerCase()
    .replace(/\s+/g, '')
    .replace(/[_-]/g, '');
}

function detectDelimiter(raw) {
  if (raw.includes('\t')) return '\t';
  if (raw.includes(',')) return ',';
  return ',';
}

function parseDelimitedLine(raw, delimiter) {
  const cells = [];
  let current = '';
  let inQuotes = false;

  for (let i = 0; i < raw.length; i += 1) {
    const char = raw[i];
    const next = raw[i + 1];
    if (char === '"' && inQuotes && next === '"') {
      current += '"';
      i += 1;
      continue;
    }
    if (char === '"') {
      inQuotes = !inQuotes;
      continue;
    }
    if (char === delimiter && !inQuotes) {
      cells.push(current.trim());
      current = '';
      continue;
    }
    current += char;
  }
  cells.push(current.trim());

  return cells;
}

function resolveHeaderMap(firstRow) {
  const headerMap = {};
  let matchedCount = 0;

  firstRow.forEach((cell, index) => {
    const token = normalizeHeaderToken(cell);
    const field = Object.keys(BULK_HEADER_ALIASES).find((key) => BULK_HEADER_ALIASES[key].includes(token));
    if (field) {
      headerMap[field] = index;
      matchedCount += 1;
    }
  });

  if (
    matchedCount >= 2
    && (Object.prototype.hasOwnProperty.call(headerMap, 'account')
      || Object.prototype.hasOwnProperty.call(headerMap, 'name'))
  ) {
    return headerMap;
  }
  return null;
}

function splitListTokens(value) {
  return String(value || '')
    .split(/[|,;/、]+/)
    .map((item) => item.trim())
    .filter(Boolean);
}

function resolveBranchId(inputValue, fallbackBranchId = null) {
  const raw = String(inputValue || '').trim();
  if (!raw) return fallbackBranchId;
  const numeric = Number(raw);
  if (Number.isFinite(numeric) && numeric > 0) return numeric;

  const normalized = normalizeHeaderToken(raw);
  const found = formBranchOptions.value.find((branch) => {
    const branchName = String(branch.name || '');
    const shortName = branchName.split('(')[0].trim();
    return normalizeHeaderToken(branchName) === normalized
      || normalizeHeaderToken(shortName) === normalized
      || normalizeHeaderToken(branch.code || '') === normalized;
  });
  return found ? Number(found.id) : null;
}

function resolveSubjectIds(value) {
  const tokens = splitListTokens(value);
  const ids = [];
  const unknown = [];

  tokens.forEach((token) => {
    const numeric = Number(token);
    if (Number.isFinite(numeric) && numeric > 0) {
      ids.push(numeric);
      return;
    }
    const key = resolveSubjectKey(token);
    const mappedId = key ? subjectKeyToId.value[key] : null;
    if (Number.isFinite(mappedId)) {
      ids.push(Number(mappedId));
      return;
    }
    unknown.push(token);
  });

  return { ids: Array.from(new Set(ids)), unknown };
}

function parseBulkRows(rawInput) {
  const lines = String(rawInput || '')
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter(Boolean);

  if (lines.length === 0) {
    return { rows: [], errors: [] };
  }

  const delimiter = detectDelimiter(lines[0]);
  const parsedLines = lines.map((line) => parseDelimitedLine(line, delimiter));
  const headerMap = resolveHeaderMap(parsedLines[0]);
  const startIndex = headerMap ? 1 : 0;
  const errors = [];
  const rows = [];
  const fallbackBranchId = resolveBranchId(bulkDefaultBranchId.value, null);

  for (let i = startIndex; i < parsedLines.length; i += 1) {
    const rowNumber = i + 1;
    const cells = parsedLines[i];
    const rowObj = {};

    BULK_FIELD_ORDER.forEach((field, index) => {
      const cellIndex = headerMap ? headerMap[field] : index;
      rowObj[field] = cellIndex == null ? '' : (cells[cellIndex] ?? '');
    });

    const account = String(rowObj.account || '').trim();
    const name = String(rowObj.name || '').trim();
    const statusRaw = String(rowObj.status || '').trim().toLowerCase();
    const statusAlias = {
      active: 'active',
      pending: 'pending',
      suspended: 'suspended',
      '在職': 'active',
      '待審核': 'pending',
      '停用': 'suspended',
    };
    const status = statusAlias[statusRaw] || statusAlias[String(rowObj.status || '').trim()] || bulkDefaultStatus.value;
    const branchId = resolveBranchId(rowObj.branch_id, fallbackBranchId);
    const multiBranches = splitListTokens(rowObj.multi_branches)
      .map((token) => resolveBranchId(token, null))
      .filter((id) => Number.isFinite(id) && id > 0 && id !== branchId);
    const { ids: subjectIds, unknown } = resolveSubjectIds(rowObj.subject_ids);

    if (!account) errors.push(`第 ${rowNumber} 列缺少帳號`);
    if (!name) errors.push(`第 ${rowNumber} 列缺少姓名`);
    if (!Number.isFinite(branchId) || branchId <= 0) errors.push(`第 ${rowNumber} 列分校無法辨識`);
    if (unknown.length > 0) errors.push(`第 ${rowNumber} 列有無法辨識的科目：${unknown.join('、')}`);

    rows.push({
      row: rowNumber,
      account,
      name,
      phone: String(rowObj.phone || '').trim() || null,
      line_id: String(rowObj.line_id || '').trim() || null,
      branch_id: Number.isFinite(branchId) ? Number(branchId) : null,
      multi_branches: Array.from(new Set(multiBranches)),
      subject_ids: subjectIds,
      status,
    });
  }

  return { rows, errors };
}

const bulkParseSummary = computed(() => {
  const parsed = parseBulkRows(bulkInputText.value);
  return {
    ...parsed,
    rowCount: parsed.rows.length,
    previewRows: parsed.rows.slice(0, 8),
  };
});

const filteredTeachers = computed(() => {
    // #145：原本只有 active/pending 兩條路徑，停用(suspended)老師被隱藏。
    // 狀態只由上方分頁決定（已移除重複的「狀態」下拉）。
    let list;
    if (tab.value === 'suspended') {
      list = teachers.value.filter(t => t.status === 'suspended');
    } else if (tab.value === 'active') {
      list = teachers.value.filter(t => t.status === 'active');
    } else {
      list = teachers.value.filter(isPendingForViewer);
    }

    if (selectedTeacherIds.value.length > 0) {
      list = list.filter(t => selectedTeacherIdSet.value.has(String(t.id)));
    }

    if (filterSubjectId.value) {
      const filterId = Number(filterSubjectId.value);
      const selectedKey = subjectIdToKey.value[filterId];
      if (selectedKey) {
        list = list.filter((teacher) => teacherSubjectKeys(teacher).includes(selectedKey));
      } else {
        list = list.filter((teacher) => (teacher.subject_ids || []).map(Number).includes(filterId));
      }
    }

    return list;
});

const hasTeacherFilters = computed(() => Boolean(
  searchQ.value.trim()
  || filterSubjectId.value
  || selectedTeacherIds.value.length > 0
  || tab.value !== 'active'
));

const pendingCount = computed(() => teachers.value.filter(isPendingForViewer).length);
const activeTeachersCount = computed(() => teachers.value.filter(t => t.status === 'active').length);
const suspendedCount = computed(() => teachers.value.filter(t => t.status === 'suspended').length);

// #4433：待審核＝帳號待審核，或有加入「你的分校」的申請（後端 approvable_branch_ids，與側欄 pending_teachers 同定義）。
// 已在職的老師核准一個分校後仍是在職；別校的申請只顯示「待審核」，由該分校主任決定。
function approvableCampusIds(teacher) {
  return (teacher?.approvable_branch_ids || []).map(Number);
}

function isPendingForViewer(teacher) {
  return teacher.status === 'pending' || approvableCampusIds(teacher).length > 0;
}

function getBranchName(bid) {
  const numericId = Number(bid);
  const found = formBranchOptions.value.find((b) => Number(b.id) === numericId);
  return found?.name || _getBranchName(bid);
}

function shortBranchName(bid) {
  return getBranchName(bid).split('(')[0].trim();
}

function getMultiBranchList(teacher) {
  const ids = teacher.branch_ids || [];
  const pending = new Set((teacher.pending_branch_ids || []).map(Number));
  const mainId = teacher.branch_id != null ? Number(teacher.branch_id) : null;
  const others = mainId != null ? ids.filter(b => Number(b) !== mainId) : ids;
  return others.map(bid => shortBranchName(bid) + (pending.has(Number(bid)) ? '（待審核）' : ''));
}

async function getAuthHeaders() {
  const { data: { session } } = await supabase.auth.getSession();
  const fallbackSession = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
  const token = session?.access_token || fallbackSession?.access_token;
  const h = { 'Content-Type': 'application/json' };
  if (token) h['Authorization'] = `Bearer ${token}`;
  return h;
}

let loadTimeout = null;
let loadRequestId = 0;
function debouncedLoad() {
  if (loadTimeout) clearTimeout(loadTimeout);
  loadTimeout = setTimeout(loadTeachers, 300);
}

const loadTeachers = async () => {
  const requestId = ++loadRequestId;
  const branch = props.branchId;
  loading.value = true;
  teachersLoadError.value = '';
  try {
    const params = new URLSearchParams();
    params.set('per_page', 'all');
    if (branch != null) params.set('branch_id', String(branch));
    if (searchQ.value.trim()) params.set('q', searchQ.value.trim());
    const headers = await getAuthHeaders();
    const res = await fetch(`${API_BASE}/teachers?${params}`, { headers });
    const data = await res.json().catch(() => ({}));
    const list = Array.isArray(data) ? data : (data?.data ?? []);
    if (!res.ok) {
      if (isCurrentListRequest(requestId, loadRequestId)) {
        teachersLoadError.value = data?.message || res.statusText || '請檢查網路連線後再試。';
      }
      return;
    }
    if (!isCurrentListRequest(requestId, loadRequestId) || branch !== props.branchId) return;
    teachers.value = list;
    confirmedTeacherCampus.value = branch;
    teachersLoaded.value = true;
  } catch (err) {
    console.error('loadTeachers error:', err);
    if (isCurrentListRequest(requestId, loadRequestId)) {
      teachersLoadError.value = '請檢查網路連線後再試。';
    }
  } finally {
    if (isCurrentListRequest(requestId, loadRequestId)) loading.value = false;
  }
};

const clearTeacherFilters = () => {
  searchQ.value = '';
  filterSubjectId.value = '';
  selectedTeacherIds.value = [];
  tab.value = 'active';
  loadTeachers();
};
async function loadSubjects() {
  try {
    const headers = await getAuthHeaders();
    const res = await fetch(`${API_BASE}/subjects`, { headers });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      subjects.value = [];
      return;
    }
    const list = Array.isArray(data) ? data : (Array.isArray(data?.data) ? data.data : []);

    // Build key mappings for CSV import / filter backward compat
    const idToKey = {};
    const keyToId = {};
    list.forEach((item) => {
      const id = Number(item.id);
      const rawName = item.name || item.Subject_Name || '';
      if (!Number.isFinite(id) || !rawName) return;
      const key = resolveSubjectKey(rawName);
      if (key) {
        idToKey[id] = key;
        if (!keyToId[key]) keyToId[key] = id;
      }
    });
    subjectIdToKey.value = idToKey;
    subjectKeyToId.value = keyToId;

    // Use API subjects directly — no hardcoded category filtering
    // Server already returns sorted by name (alphabetical)
    subjects.value = list
      .map((item) => ({
        id: Number(item.id),
        name: item.name || item.Subject_Name || '',
        campus_id: item.campus_id ?? null,
      }))
      .filter((item) => Number.isFinite(item.id) && item.id > 0 && item.name !== '');
  } catch (_) {
    subjects.value = [];
    subjectIdToKey.value = {};
    subjectKeyToId.value = {};
  }
}

async function loadAllBranchOptions() {
  try {
    const res = await fetch(`${API_BASE}/branches`, { cache: 'no-store' });
    const data = await res.json().catch(() => []);
    if (!res.ok || !Array.isArray(data) || data.length === 0) {
      allBranchOptions.value = BRANCHES.value || [];
      return;
    }
    allBranchOptions.value = data
      .map((b) => ({
        ...b,
        id: Number(b.id),
      }))
      .filter((b) => Number.isFinite(b.id));
  } catch (_) {
    allBranchOptions.value = BRANCHES.value || [];
  }
}

const managementBlocked = (teacher) => teacher?.profile_management_blocked_by_director_grant === true;

function openTeacherCreate(event) {
  teacherFormTrigger.value = event.currentTarget;
  form.value.branch_id = resolveDefaultFormBranchId();
  showAddModal.value = true;
}

function restoreTeacherFormTrigger(event, fallbackSelector = '#teacher-create-action') {
  event.preventDefault();
  const trigger = teacherFormTrigger.value;
  (trigger?.isConnected && !trigger.disabled ? trigger : document.querySelector(fallbackSelector))?.focus();
}

const editTeacher = (teacher, event, cards = false) => {
  if (managementBlocked(teacher) || (cards && !teacherRosterReady.value)) return;
  cardOnly.value = cards;
  teacherFormTrigger.value = event?.currentTarget || document.activeElement;
  editingId.value = teacher.id;
  const mainId = teacher.branch_id != null ? Number(teacher.branch_id) : null;
  const branchIds = teacher.branch_ids || [];
  const multiOnly = mainId != null ? branchIds.filter(b => Number(b) !== mainId) : branchIds;
  const rb = {};
  if (teacher.rfid_by_branch && typeof teacher.rfid_by_branch === 'object') {
    Object.entries(teacher.rfid_by_branch).forEach(([k, v]) => {
      if (v != null && String(v).trim() !== '') rb[k] = String(v).trim();
    });
  } else if (teacher.rfid && mainId != null && Number.isFinite(mainId)) {
    rb[String(mainId)] = String(teacher.rfid).trim();
  }
  originalCards.value = { ...rb };
  form.value = {
    username: teacher.username,
    account: teacher.account || teacher.email || '',
    phone: teacher.phone || '',
    line_id: teacher.line_id || '',
    branch_id: teacher.branch_id,
    multi_branches: multiOnly,
    subject_ids: (teacher.subject_ids || []).map(Number).filter((id) => Number.isInteger(id) && id > 0),
    subject_level_scopes: Array.isArray(teacher.subject_level_scopes)
      ? teacher.subject_level_scopes
        .map((s) => ({ subject_id: Number(s.subject_id), level: String(s.level) }))
        .filter((s) => Number.isFinite(s.subject_id) && s.subject_id > 0 && ['elementary', 'junior', 'high'].includes(s.level))
      : [],
    status: teacher.status || 'active',
    employment_type: teacher.employment_type || 'full_time',
    rfid_by_branch: rb
  };
};

const approveTeacher = async (teacher) => {
  const campusIds = approvableCampusIds(teacher);
  const keys = campusIds.map(campusId => campusLinkKey(teacher.id, campusId));
  if (!teacherRosterReady.value || keys.some(key => pendingCampusLinks.has(key))) return;
  if (!confirm('確認核准此老師？核准後將成為正式老師，可進行排課。')) return;
  const viewingCampus = props.branchId;
  const stillViewingCampus = () => linkReviewMounted && props.branchId === viewingCampus;
  const resolvedLinks = [];
  let approved = false;
  keys.forEach(key => pendingCampusLinks.add(key));
  try {
    const headers = await getAuthHeaders();
    if (!stillViewingCampus() || !teacherRosterReady.value) return;
    // #4433：先核准加入你分校的申請（管理權只來自已核准的分校），再把帳號改為在職。
    const steps = [
      ...campusIds.map(campusId => ({ campusId, path: `profiles/${teacher.id}/campus-links/${campusId}/approve`, init: { method: 'POST', headers } })),
      { path: `profiles/${teacher.id}`, init: { method: 'PUT', headers, body: JSON.stringify({ status: 'active' }) } },
    ];
    for (const { campusId, path, init } of steps) {
      const res = await fetch(`${API_BASE}/${path}`, init);
      if (!res.ok) {
        const j = await res.json().catch(() => ({}));
        if (stillViewingCampus()) alert('核准失敗：' + (j?.message || res.statusText));
        return;
      }
      if (campusId != null) resolvedLinks.push({ teacherId: Number(teacher.id), campusId, action: 'approve' });
    }
    approved = true;
    if (stillViewingCampus()) tab.value = 'active';
  } catch {
    if (stillViewingCampus()) alert('核准失敗，請稍後再試');
  } finally {
    const previousListRequest = loadRequestId;
    if (resolvedLinks.length) campusLinkResults.value = resolvedLinks;
    if (approved && stillViewingCampus() && previousListRequest === loadRequestId) void loadTeachers();
    if (approved || resolvedLinks.length) window.dispatchEvent(new CustomEvent('alltrue-refresh-badges'));
    keys.forEach(key => pendingCampusLinks.delete(key));
  }
};

// #4433：只決定這一個分校的加入申請；老師的帳號狀態與其他分校不變。
const linkDecision = ref(null);
const linkDecisionSaving = ref(false);
const linkDecisionError = ref('');
let linkReviewMounted = true;
onBeforeUnmount(() => { linkReviewMounted = false; });
const linkDecisionText = computed(() => {
  const d = linkDecision.value;
  if (!d) return '';
  const name = d.teacher?.username || '老師';
  const campus = shortBranchName(d.campusId);
  return d.action === 'approve'
    ? `核准「${name}」加入${campus}？核准後可在${campus}排課；其他分校不受影響。`
    : `拒絕「${name}」加入${campus}？只會移除這個分校的申請，其他分校不受影響。`;
});

function decideCampusLink(teacher, campusId, action, event) {
  if (campusLinkUnavailable(teacher.id, campusId)) return;
  teacherFormTrigger.value = event.currentTarget;
  linkDecisionError.value = '';
  linkDecision.value = { teacher, campusId, action, viewingCampus: props.branchId };
}

function closeLinkDecision() {
  if (!linkDecisionSaving.value) linkDecision.value = null;
}

function campusLinkUnavailable(teacherId, campusId) {
  return !teacherRosterReady.value || linkDecisionSaving.value || isCampusLinkPending(teacherId, campusId);
}

watch(campusLinkResults, (results) => {
  const showsResolvedLink = teachers.value.some(teacher => {
    const pending = [...(teacher.pending_branch_ids || []).map(Number), ...approvableCampusIds(teacher)];
    return results.some(result => result.teacherId === Number(teacher.id) && pending.includes(result.campusId));
  });
  if (!showsResolvedLink && !loading.value) return;
  teachers.value = teachers.value.map(teacher => {
    const decided = results.filter(result => result.teacherId === Number(teacher.id));
    if (!decided.length) return teacher;
    const remaining = ids => (ids || []).filter(id => !decided.some(result => result.campusId === Number(id)));
    return {
      ...teacher,
      pending_branch_ids: remaining(teacher.pending_branch_ids),
      approvable_branch_ids: remaining(teacher.approvable_branch_ids),
      branch_ids: teacher.branch_ids?.filter(id => !decided.some(result => result.action === 'reject' && result.campusId === Number(id))),
    };
  });
  void loadTeachers();
}, { flush: 'sync' });

async function submitLinkDecision() {
  const d = linkDecision.value;
  if (!d || d.viewingCampus !== props.branchId || campusLinkUnavailable(d.teacher.id, d.campusId)) return;
  const key = campusLinkKey(d.teacher.id, d.campusId);
  const sameCampus = () => linkReviewMounted && d.viewingCampus === props.branchId;
  const stillOpen = () => sameCampus() && linkDecision.value === d;
  const verb = d.action === 'approve' ? '核准' : '拒絕';
  pendingCampusLinks.add(key);
  linkDecisionSaving.value = true;
  linkDecisionError.value = '';
  try {
    const headers = await getAuthHeaders();
    if (!stillOpen() || !teacherRosterReady.value) return;
    const res = await fetch(`${API_BASE}/profiles/${d.teacher.id}/campus-links/${d.campusId}/${d.action}`, { method: 'POST', headers });
    const j = await res.json().catch(() => ({}));
    if (!res.ok) {
      if (stillOpen()) linkDecisionError.value = `${verb}失敗：${j?.message || res.statusText}`;
      return;
    }
    if (stillOpen()) linkDecision.value = null;
    if (sameCampus()) toast.success(j?.message || `已${verb}`);
    campusLinkResults.value = [{ teacherId: Number(d.teacher.id), campusId: d.campusId, action: d.action }];
    window.dispatchEvent(new CustomEvent('alltrue-refresh-badges'));
  } catch {
    if (stillOpen()) linkDecisionError.value = `${verb}失敗，請稍後再試`;
  } finally {
    pendingCampusLinks.delete(key);
    linkDecisionSaving.value = false;
  }
}

function navigateToSchedule(teacherId, target) {
  emit('navigate-to-schedule', { teacherId, target: target || 'course-mgmt' });
}

async function resetTeacherPassword(teacher) {
  if (managementBlocked(teacher)) return;
  const name = teacher?.username || '老師';
  const account = teacher?.account || teacher?.email || '';
  if (!confirm(`確認重設「${name}」的密碼？`)) return;

  try {
    const headers = await getAuthHeaders();
    const res = await fetch(`${API_BASE}/profiles/${teacher.id}/reset-password`, {
      method: 'POST',
      headers,
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      alert(`重設失敗：${json?.message || res.statusText}`);
      return;
    }

    const newPassword = String(json?.temporary_password || '').trim();
    if (!newPassword) {
      alert('重設成功，但未取得新密碼，請稍後重試。');
      return;
    }

    temporaryPasswords.value = {
      ...temporaryPasswords.value,
      [teacher.id]: newPassword,
    };
    try {
      await navigator.clipboard.writeText(`${json?.account || account},${newPassword}`);
      alert(`已重設密碼。\n帳號：${json?.account || account}\n新密碼：${newPassword}\n（已複製到剪貼簿）`);
    } catch (_) {
      alert(`已重設密碼。\n帳號：${json?.account || account}\n新密碼：${newPassword}`);
    }
  } catch (error) {
    alert(`重設失敗：${error?.message || '未知錯誤'}`);
  }
}

async function deleteTeacher(teacher) {
  if (managementBlocked(teacher)) return;
  const name = teacher?.username || '老師';
  const account = teacher?.account || teacher?.email || '';
  const confirmed = confirm(
    `確認刪除「${name}」？\n帳號：${account || '—'}\n\n提醒：已有授課/評量資料的老師不可刪除，請改用停用。`,
  );
  if (!confirmed) return;

  try {
    const headers = await getAuthHeaders();
    const res = await fetch(`${API_BASE}/profiles/${teacher.id}`, {
      method: 'DELETE',
      headers,
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok) {
      const dep = json?.dependency_counts;
      if (dep && typeof dep === 'object') {
        const lines = Object.entries(dep)
          .filter(([, count]) => Number(count) > 0)
          .map(([table, count]) => `${table}: ${count}`);
        alert(`無法刪除：已有歷史資料\n${lines.join('\n')}`);
      } else {
        alert(`刪除失敗：${json?.message || res.statusText}`);
      }
      return;
    }

    const next = { ...temporaryPasswords.value };
    delete next[teacher.id];
    temporaryPasswords.value = next;

    await loadTeachers();
    alert(`已刪除老師：${name}`);
  } catch (error) {
    alert(`刪除失敗：${error?.message || '未知錯誤'}`);
  }
}

function openBulkModal(event) {
  teacherFormTrigger.value = event.currentTarget;
  showBulkModal.value = true;
  bulkError.value = '';
  bulkResult.value = null;
  bulkDefaultBranchId.value = resolveDefaultFormBranchId();
  bulkDefaultStatus.value = 'active';
}

function closeBulkModal() {
  showBulkModal.value = false;
  bulkSubmitting.value = false;
  bulkError.value = '';
  bulkResult.value = null;
  bulkLastSubmittedRows.value = [];
  bulkInputText.value = '';
}

function buildBulkCredentialText(createdRows = []) {
  // Account and name are user inputs. Keep formula-like values literal in spreadsheets.
  const spreadsheetText = (value) => String(value ?? '').replace(/^(?=[\t\r\n]|\s*[=+\-@＝＋－＠])/u, "'");
  const lines = ['帳號,姓名,初始密碼,主分校編號'];
  createdRows.forEach((row) => {
    lines.push([
      spreadsheetText(row.account),
      spreadsheetText(row.name),
      row.initial_password || '',
      row.branch_id ?? '',
    ].map((v) => `"${String(v).replaceAll('"', '""')}"`).join(','));
  });
  return lines.join('\n');
}

async function copyBulkCredentials() {
  const createdRows = bulkResult.value?.created || [];
  if (!createdRows.length) return;
  const text = buildBulkCredentialText(createdRows);
  try {
    await navigator.clipboard.writeText(text);
    alert('帳密清單已複製到剪貼簿。');
  } catch (_) {
    alert('複製失敗，請改用下載 CSV。');
  }
}

function downloadBulkCredentialsCsv() {
  const createdRows = bulkResult.value?.created || [];
  if (!createdRows.length) return;
  const text = `\uFEFF${buildBulkCredentialText(createdRows)}`;
  const blob = new Blob([text], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `老師帳密_${ymdInTaipei()}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

function rowsToBulkInput(rows = []) {
  const lines = ['帳號,姓名,電話,主分校,可授科目,兼職分校,LINE,狀態'];
  rows.forEach((row) => {
    lines.push([
      row.account || '',
      row.name || '',
      row.phone || '',
      row.branch_id || '',
      (row.subject_ids || []).join('|'),
      (row.multi_branches || []).join('|'),
      row.line_id || '',
      row.status || 'active',
    ].map((v) => `"${String(v).replaceAll('"', '""')}"`).join(','));
  });
  return lines.join('\n');
}

function refillBulkWithFailedRows() {
  const failedRows = (bulkResult.value?.failed || [])
    .map((item) => Number(item.row))
    .filter((row) => Number.isFinite(row));
  if (!failedRows.length) return;

  const failedSet = new Set(failedRows);
  // The API numbers submitted items from 1. Preview row numbers include CSV headers.
  const rows = (bulkLastSubmittedRows.value || []).filter((_, index) => failedSet.has(index + 1));
  bulkInputText.value = rowsToBulkInput(rows);
  bulkResult.value = null;
  bulkError.value = '';
}

async function submitBulkTeachers() {
  if (bulkSubmitting.value) return;
  bulkError.value = '';
  const parsed = bulkParseSummary.value;
  if (!parsed.rows.length) {
    bulkError.value = '請先貼上批次資料。';
    return;
  }

  if (parsed.errors.length > 0) {
    const shouldContinue = confirm(`偵測到 ${parsed.errors.length} 個格式問題，仍要送出嗎？`);
    if (!shouldContinue) return;
  }

  const defaultBranchId = bulkDefaultBranchId.value || null;
  const defaultStatus = bulkDefaultStatus.value;
  bulkSubmitting.value = true;
  try {
    const headers = await getAuthHeaders();
    const payload = {
      default_branch_id: defaultBranchId,
      teachers: parsed.rows.map((row) => ({
        name: row.name,
        account: row.account,
        phone: row.phone,
        branch_id: row.branch_id,
        multi_branches: row.multi_branches,
        line_id: row.line_id,
        subject_ids: row.subject_ids,
        status: row.status || defaultStatus,
      })),
    };

    const res = await fetch(`${API_BASE}/profiles/bulk-teachers`, {
      method: 'POST',
      headers,
      body: JSON.stringify(payload),
    });
    const json = await res.json().catch(() => ({}));

    bulkLastSubmittedRows.value = parsed.rows;
    bulkResult.value = {
      created: Array.isArray(json?.created) ? json.created : [],
      failed: Array.isArray(json?.failed) ? json.failed : [],
      summary: json?.summary || {
        total: parsed.rows.length,
        created: Array.isArray(json?.created) ? json.created.length : 0,
        failed: Array.isArray(json?.failed) ? json.failed.length : 0,
      },
    };

    if (bulkResult.value.created.length > 0) {
      const nextPasswords = { ...temporaryPasswords.value };
      bulkResult.value.created.forEach((item) => {
        const userId = Number(item?.user_id);
        const pwd = String(item?.initial_password || '');
        if (Number.isFinite(userId) && userId > 0 && pwd) {
          nextPasswords[userId] = pwd;
        }
      });
      temporaryPasswords.value = nextPasswords;
    }

    if (!res.ok && (bulkResult.value.created?.length || 0) === 0) {
      bulkError.value = json?.message || '批次建立失敗';
      return;
    }

    if ((bulkResult.value.created?.length || 0) > 0) {
      await loadTeachers();
    }
  } catch (error) {
    bulkError.value = error?.message || '批次建立失敗，請稍後再試。';
  } finally {
    bulkSubmitting.value = false;
  }
}

const closeModal = () => {
  cardOnly.value = false;
  originalCards.value = {};
  showAddModal.value = false;
  editingId.value = null;
  formError.value = '';
  formSubjectSelectionChanged.value = false;
  const branchId = resolveDefaultFormBranchId();
  form.value = {
    username: '', account: '', password: 'teacher123', phone: '', line_id: '',
    branch_id: branchId, multi_branches: [], subject_ids: [], subject_level_scopes: [], status: 'active', employment_type: 'full_time', rfid_by_branch: {}
  };
};

const pendingRfidReads = new Map();

function unbindRfidForCampus(campusId) {
  pendingRfidReads.delete(campusId);
  form.value.rfid_by_branch = { ...form.value.rfid_by_branch, [String(campusId)]: '' };
}

const bindRfidFromTempForCampus = async (campusId) => {
  const cid = Number(campusId);
  if (!isEditing.value || form.value.status === 'suspended') return;
  if (!cardCampusIds.value.includes(cid)) {
    formError.value = '分校無效';
    return;
  }
  const targetForm = form.value;
  const viewingCampus = props.branchId;
  const request = Symbol();
  pendingRfidReads.set(cid, request);
  const isCurrent = () => form.value === targetForm && props.branchId === viewingCampus
    && targetForm.status !== 'suspended' && cardCampusIds.value.includes(cid) && pendingRfidReads.get(cid) === request;
  try {
    const headers = await getAuthHeaders();
    if (!isCurrent()) return;
    const res = await fetch(`${API_BASE}/temp-rfid?campus_id=${cid}`, { headers });
    const json = await res.json().catch(() => ({}));
    if (!isCurrent()) return;
    if (!res.ok) {
      formError.value = `取得暫存 RFID 失敗（HTTP ${res.status}）${json?.message ? '：' + json.message : ''}`;
      return;
    }
    if (json?.data?.rfid) {
      targetForm.rfid_by_branch = { ...targetForm.rfid_by_branch, [String(cid)]: json.data.rfid };
      formError.value = '';
    } else {
      formError.value = '暫無刷卡資料，請先於該分校刷卡後 5 分鐘內點擊讀取';
    }
  } catch (e) {
    if (isCurrent()) formError.value = '取得暫存 RFID 失敗';
  } finally {
    if (pendingRfidReads.get(cid) === request) pendingRfidReads.delete(cid);
  }
};

const cardStatusUnconfirmed = '無法確認分校卡片狀態，請重新整理後核對，先不要配發。';

const submitForm = async () => {
  if (formSaving.value || (cardOnly.value && !hasCardChanges.value)) return;
  const target = form.value;
  formError.value = '';
  if (!form.value.username) { formError.value = '請輸入姓名'; return; }
  formSaving.value = true;
  try {
    const headers = await getAuthHeaders();
    if (target !== form.value) return;
    const subjectIds = (form.value.subject_ids || []).map(Number).filter((sid) => Number.isFinite(sid));
    if (isEditing.value) {
      if (!cardOnly.value && !form.value.account) { formError.value = '請輸入登入帳號'; return; }
      const changes = cardChanges.value;
      const body = cardOnly.value ? {} : {
        username: form.value.username,
        account: form.value.account,
        branch_id: form.value.branch_id,
        multi_branches: form.value.multi_branches || [],
        status: form.value.status,
        employment_type: form.value.employment_type || 'full_time',
        phone: form.value.phone || null,
        line_id: form.value.line_id || null,
      };
      if (hasCardChanges.value) body.rfid_by_branch = changes;
      // Both fields replace stored assignments, so include them only after an explicit selection change.
      if (!cardOnly.value && formSubjectSelectionChanged.value) {
        body.subject_ids = subjectIds;
        body.subject_level_scopes = normalizedSubjectLevelScopesForSubmit();
      }
      const res = await fetch(`${API_BASE}/profiles/${editingId.value}`, {
        method: 'PUT',
        headers,
        body: JSON.stringify(body)
      });
      const j = await res.json().catch(() => ({}));
      if (target !== form.value) return;
      if (!res.ok) {
        formError.value = res.status === 422 && /^RFID.*已被其他老師使用/.test(j?.message || '')
          ? '這張卡仍綁在其他老師名下。先核對原持卡人與分校。若已停用，請到「停用」選「退卡」，解除綁定並儲存後再配發。'
          : j?.message || '更新失敗';
        return;
      }
      if (cardOnly.value && (Number(j?.id) !== Number(editingId.value) || !j?.rfid_by_branch
        || Object.entries(changes).some(([bid, value]) => (j.rfid_by_branch[bid] || '') !== value))) {
        formError.value = cardStatusUnconfirmed;
        return;
      }
    } else {
      if (!form.value.account) { formError.value = '請輸入登入帳號'; return; }
      if (!form.value.password) { formError.value = '請輸入密碼'; return; }
      if (String(form.value.password).length < 8) { formError.value = '密碼至少 8 個字元'; return; }
      const body = {
        name: form.value.username,
        account: form.value.account,
        password: form.value.password,
        role: 'teacher',
        campus_id: form.value.branch_id,
        branch_id: form.value.branch_id,
        multi_branches: form.value.multi_branches || [],
        status: form.value.status,
        employment_type: form.value.employment_type || 'full_time',
        phone: form.value.phone || null,
        line_id: form.value.line_id || null,
        subject_ids: subjectIds,
        subject_level_scopes: normalizedSubjectLevelScopesForSubmit(),
      };
      const res = await fetch(`${API_BASE}/profiles`, {
        method: 'POST',
        headers,
        body: JSON.stringify(body)
      });
      const j = await res.json().catch(() => ({}));
      if (!res.ok) {
        const details = j?.errors ? Object.values(j.errors).flat().join(' ') : '';
        formError.value = details || j?.message || '新增失敗';
        return;
      }
    }
    closeModal();
    await loadTeachers();
  } catch (err) {
    if (target === form.value) {
      formError.value = cardOnly.value ? cardStatusUnconfirmed : err?.message || '儲存失敗，請稍後再試';
    }
  } finally {
    formSaving.value = false;
  }
};

watch(() => props.branchId, () => {
  if (cardOnly.value) closeModal();
  teachers.value = [];
  teachersLoaded.value = false;
  confirmedTeacherCampus.value = null;
  selectedTeacherIds.value = [];
  if (linkDecision.value) {
    teacherFormTrigger.value = null;
    linkDecision.value = null;
  }
  const fallbackBranch = resolveDefaultFormBranchId();
  if (!showAddModal.value && !isEditing.value) {
    form.value.branch_id = fallbackBranch;
  }
  if (!showBulkModal.value) bulkDefaultBranchId.value = fallbackBranch;
  loadTeachers();
}, { flush: 'sync' });
onMounted(() => {
  loadAllBranchOptions();
  loadTeachers();
  loadSubjects();
});

watch(showAddModal, (opened) => {
  if (opened && subjects.value.length === 0) {
    loadSubjects();
  }
  if (opened && formBranchOptions.value.length === 0) {
    loadAllBranchOptions();
  }
});

watch(showBulkModal, (opened) => {
  if (opened && subjects.value.length === 0) {
    loadSubjects();
  }
  if (opened && formBranchOptions.value.length === 0) {
    loadAllBranchOptions();
  }
});
</script>

<style scoped>
.teachers-page {
  font-family: 'Noto Sans TC', 'Inter', 'Microsoft JhengHei', sans-serif;
  letter-spacing: 0.01em;
}

.teachers-card {
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.06);
  border: 1px solid var(--ds-hairline);
}


.teacher-card-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 300px), 1fr));
  gap: 16px;
  align-items: stretch;
}

.teacher-profile-card {
  border: 1px solid var(--ds-hairline);
  border-radius: 12px;
  background: var(--ds-canvas);
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  transition: box-shadow 0.2s;
}

.teacher-profile-card:hover {
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.12);
}

.tpc-head {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 16px 16px 12px;
  border-bottom: 1px solid var(--ds-canvas-soft);
}

.tpc-avatar {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  color: var(--ds-canvas);
  font-size: 20px;
  font-weight: 700;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.15);
}

.tpc-head-text {
  flex: 1;
  min-width: 0;
}

.tpc-name {
  margin: 0;
  font-size: var(--tpl-text-list);
  font-weight: 700;
  color: var(--ds-ink);
  line-height: 1.25;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  min-width: 0;
}
.tpc-name-text {
  min-width: 0;
  overflow-wrap: anywhere;
}

.tpc-account.mono {
  margin: 4px 0 0;
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-mute);
  overflow-wrap: anywhere;
}

.tpc-status.status-tag {
  flex-shrink: 0;
  align-self: flex-start;
}

.tpc-body {
  padding: 12px 16px 14px;
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.tpc-row {
  display: flex;
  gap: 10px;
  font-size: var(--tpl-text-body);
  line-height: 1.45;
}

.tpc-row-tags {
  align-items: flex-start;
}

.tpc-label {
  flex: 0 0 4.3em;
  color: var(--ds-ink-mute);
  font-weight: 600;
  font-size: var(--tpl-text-caption);
  text-transform: uppercase;
  letter-spacing: 0.04em;
  padding-top: 2px;
}

.tpc-value {
  color: var(--ds-ink-mute);
  min-width: 0;
  overflow-wrap: anywhere;
}

.tpc-tags {
  flex: 1;
  min-width: 0;
}

.tpc-rfid-block .tpc-label {
  padding-top: 4px;
}

.tpc-rfid-inner {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.tpc-temp-pw.mono {
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-mute);
}

.tpc-scope-summary {
  align-items: flex-start;
}

.tpc-scope-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.scope-chip {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 6px;
  font-size: var(--tpl-text-caption);
  font-weight: 600;
  max-width: 100%;
  overflow-wrap: anywhere;
  line-height: 1.6;
}


.scope-summary-cell {
  font-size: 12px;
  line-height: 1.45;
  color: var(--ds-ink-mute);
  max-width: 220px;
}

.scope-table-wrap {
  overflow-x: auto;
  border: 1px solid var(--ds-hairline);
  border-radius: 10px;
  background: var(--ds-canvas);
}

.scope-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.92rem;
}

.scope-table th,
.scope-table td {
  border: 1px solid var(--ds-hairline);
  padding: 8px 10px;
  text-align: center;
}

.scope-table th:first-child,
.scope-table td:first-child {
  text-align: left;
}

.teacher-editor .scope-table {
  table-layout: fixed;
  overflow-wrap: anywhere;
}
.teacher-editor .scope-table th,
.teacher-editor .scope-table td { padding: 4px; }
.teacher-editor .scope-table tr > :first-child { width: 40%; }
.teacher-editor .teacher-scope-choice {
  display: grid;
  place-items: center;
  min-height: 44px;
  margin: 0;
}
.teacher-editor .teacher-scope-choice input { width: auto; }

.tpc-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 12px 16px 16px;
  border-top: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas-soft);
}

.tpc-management-note {
  flex-basis: 100%;
  color: var(--ds-ink-secondary);
  font-size: var(--ds-font-size-sm);
  line-height: 1.4;
}
.teachers-insights-disclosure {
  margin: 0 0 var(--ds-space-3);
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-lg, 12px);
  background: var(--ds-canvas-soft);
}
.teachers-insights-disclosure summary {
  display: grid;
  grid-template-columns: auto auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 4px 8px;
  min-height: 48px;
  padding: 8px 13px;
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-caption);
  font-weight: 700;
  cursor: pointer;
  list-style: none;
}
.teachers-insights-disclosure summary::-webkit-details-marker { display: none; }
.teachers-insights-disclosure summary > .material-symbols-outlined { color: var(--ds-ink-mute); font-size: 18px; }
.teachers-insights-disclosure summary > .material-symbols-outlined:last-child { transition: transform 160ms ease; }
.teachers-insights-disclosure[open] summary > .material-symbols-outlined:last-child { transform: rotate(180deg); }
.teachers-insights-disclosure summary:focus-visible { outline: 3px solid var(--ds-info-wash); outline-offset: 2px; border-radius: 5px; }
.teachers-insights-disclosure__title { color: var(--ds-ink); }
.teachers-insights-disclosure__hint { color: var(--ds-ink-mute); font-weight: 500; }
.teachers-insights-disclosure__body { display: grid; gap: 12px; padding: 0 13px 13px; }

@media (max-width: 639px) {
  .teachers-insights-disclosure summary { grid-template-columns: auto minmax(0, 1fr) auto; }
  .teachers-insights-disclosure__hint { grid-column: 2; }
  .teachers-insights-disclosure summary > .material-symbols-outlined:last-child {
    grid-column: 3;
    grid-row: 1 / span 2;
  }
}

.bulk-result-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}


.action-group {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  min-width: 280px;
}

.action-group .small {
  min-height: 30px;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 600;
}

.status-tag {
    padding: 2px 6px;
    border-radius: 4px;
    font-size: 0.8em;
}
.status-tag.active { background: var(--ds-success-wash); color: var(--ds-success-text); }
.status-tag.pending { background: var(--ds-warning-wash); color: var(--ds-warning-text); }
.status-tag.suspended { background: var(--ds-danger-wash); color: var(--ds-danger-text); }
.status-tag.tpc-parttime { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); margin-left: 4px; }

.badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 20px;
    min-height: 20px;
    padding: 0 6px;
    border: 1px solid transparent;
    border-radius: 999px;
    font-size: 0.75em;
    font-weight: 700;
    line-height: 1;
}
.badge--pending {
    background: var(--ds-warning-wash);
    border-color: color-mix(in srgb, var(--ds-warning) 28%, transparent);
    color: var(--ds-warning);
}
.badge--suspended {
    background: var(--ds-danger-wash);
    border-color: color-mix(in srgb, var(--ds-danger) 28%, transparent);
    color: var(--ds-danger);
}

.form-group { margin-bottom: 16px; }
.form-group label { display: block; margin-bottom: 4px; font-weight: bold; }
.form-group input, .form-group select { width: 100%; padding: 8px; border: 1px solid var(--ds-hairline); border-radius: 4px; }
.form-group textarea { width: 100%; padding: 8px; border: 1px solid var(--ds-hairline); border-radius: 4px; resize: vertical; font-family: monospace; }
.checkbox-group { display: flex; flex-wrap: wrap; gap: 8px; }
.teacher-editor .form-group input:not([type='checkbox']),
.teacher-editor .form-group select { min-height: 44px; }
.teacher-editor .branch-chip { display: flex; min-height: 44px; }
.teacher-editor .branch-chip:focus-within { outline: 2px solid var(--ds-focus-ring); outline-offset: 2px; }
.teacher-editor .rfid-bind-row { flex-wrap: wrap; }
.teacher-editor .rfid-bind-row input { flex-basis: 100%; }
.teacher-editor .rfid-bind-row button { min-height: 44px; }

.branch-chip-group {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.branch-chip {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 4px 10px;
  border-radius: 8px;
  border: 1px solid var(--ds-hairline);
  background: var(--ds-canvas-soft);
  cursor: pointer;
  font-size: 13px;
  font-weight: 500;
  color: var(--ds-ink-mute);
  transition: border-color 0.15s, background 0.15s;
  user-select: none;
}

.branch-chip:hover {
  border-color: var(--primary);
  background: var(--primary-bg);
}

.branch-chip.selected {
  border-color: var(--primary);
  background: var(--primary-bg);
  color: var(--ds-primary-text);
  font-weight: 700;
}
.branch-chip.disabled {
  opacity: 0.5;
  cursor: default;
  border-color: var(--ds-hairline);
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
}
.branch-chip.disabled:hover { border-color: var(--ds-hairline); background: var(--ds-canvas-soft); }
.form-group .hint { font-size: 12px; color: var(--ds-ink-mute); margin-bottom: 8px; font-weight: normal; }

.rfid-bind-row {
  display: flex;
  gap: 8px;
  align-items: center;
}
.rfid-bind-row input {
  flex: 1;
  padding: 8px 12px;
  border: 1px solid var(--ds-hairline);
  border-radius: 4px;
}
.rfid-bind-row input[readonly] {
  background: var(--ds-canvas-soft);
  color: var(--ds-ink);
  cursor: default;
}

.rfid-branch-block {
  margin-bottom: 12px;
  padding: 10px 12px;
  border: 1px solid var(--ds-hairline);
  border-radius: 8px;
  background: var(--ds-canvas-soft);
}
.rfid-branch-title {
  font-size: 12px;
  font-weight: 700;
  color: var(--ds-ink-mute);
  margin-bottom: 8px;
}
.rfid-multi-cell {
  display: flex;
  flex-direction: column;
  gap: 4px;
  margin-bottom: 6px;
}
.rfid-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-size: var(--tpl-text-caption);
}
.rfid-branch-mini {
  color: var(--ds-ink-mute);
  font-weight: 600;
}

.rfid-tag {
  font-size: 0.8em;
  font-family: monospace;
  color: var(--ds-ink-secondary);
  font-variant-numeric: tabular-nums;
  font-weight: 600;
  overflow-wrap: anywhere;
}

.chip-check {
  font-size: 12px;
  width: 14px;
  color: var(--ds-primary-text);
}

.branch-tag {
  display: inline-block;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  padding: 3px 9px;
  border-radius: 12px;
  font-size: var(--tpl-text-caption);
  font-weight: 600;
  margin: 2px 4px 2px 0;
  max-width: 100%;
  overflow-wrap: anywhere;
}

.no-support {
  color: var(--ds-ink-mute);
  font-size: 0.85em;
}

.empty-state {
  border: 1px dashed var(--ds-hairline);
  border-radius: 10px;
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  padding: 18px;
  text-align: center;
}

.teachers-list-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}

.teachers-list-state > span {
  color: var(--ds-ink-mute);
}

.teachers-list-state--error strong,
.teachers-refresh-state--error {
  color: var(--ds-danger);
}

.teachers-list-state__action {
  margin-top: 4px;
  border: 1px solid var(--ds-hairline-input);
  border-radius: var(--ds-radius-md, 6px);
  background: var(--ds-canvas);
  color: var(--ds-ink);
  cursor: pointer;
  padding: 6px 12px;
}

.teachers-refresh-state {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 12px;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-md, 6px);
  background: var(--ds-canvas-soft);
  color: var(--ds-ink-mute);
  padding: 8px 10px;
  font-size: 13px;
}

.teachers-refresh-state .teachers-list-state__action {
  margin: 0 0 0 auto;
}

.bulk-row {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.bulk-preview,
.bulk-result {
  margin: 12px 0;
  border: 1px solid var(--ds-hairline);
  border-radius: 8px;
  padding: 12px;
}

.bulk-preview-title {
  font-size: var(--tpl-text-caption);
  color: var(--ds-ink-mute);
  margin-bottom: 8px;
}

.bulk-result-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  margin-bottom: 10px;
}

.teacher-table.compact th,
.teacher-table.compact td {
  padding: 8px;
  font-size: var(--tpl-text-caption);
  overflow-wrap: anywhere;
}

.mono {
  font-family: monospace;
  font-size: 13px;
  letter-spacing: 0.02em;
}

@media (max-width: 960px) {
  .action-group {
    min-width: 220px;
  }
}
</style>
