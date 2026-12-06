<template>
  <main class="bugs-page" :class="cn(pageShell, 'tw:gap-0')">
    <PageHeader
      :title="pageTitle"
      :context="pageDesc"
      class="tw:mb-3"
      data-guide="bugs-header"
    />

    <div v-if="branchId == null" class="card empty-card">
      <AtEmpty
        icon="rate_review"
        title="請先選擇分校"
        description="選擇分校後，這裡會顯示意見與建議及處理進度。"
      />
    </div>

    <TabsRoot
      v-else
      :model-value="pageTab"
      activation-mode="manual"
      :unmount-on-hide="true"
      @update:model-value="selectPageTab"
    >
      <TabsList
        v-if="isSuperAdmin"
        :class="cn(pageTabs.list, 'tw:mb-3 tw:grid tw:grid-cols-2 tw:gap-2 tw:overflow-visible')"
        aria-label="意見與建議與家長回饋"
        data-guide="bugs-page-tabs"
      >
        <TabsTrigger value="bugs" :class="cn(pageTabs.tab(pageTab === 'bugs'), reportTabClass)">
          意見與建議
        </TabsTrigger>
        <TabsTrigger value="feedback" :class="cn(pageTabs.tab(pageTab === 'feedback'), reportTabClass)">
          家長回饋
          <StatusBadge v-if="pfUnreadCount > 0" tone="warning" class="tw:tabular-nums">
            {{ pfUnreadCount }}<span class="tw:sr-only"> 則未讀</span>
          </StatusBadge>
        </TabsTrigger>
      </TabsList>

      <!-- ═══ 家長回饋 Tab（super_admin only）═══ -->
      <TabsContent
        v-if="isSuperAdmin"
        value="feedback"
        class="card pf-admin-card"
      >
        <!-- 篩選 -->
        <div class="pf-filter-row">
          <div class="report-field tw:flex-1">
            <label for="parent-feedback-category" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">回饋類型</label>
            <select id="parent-feedback-category" ref="pfCategoryInput" v-model="pfCategoryFilter" :class="reportFieldControl">
              <option value="">全部類型</option>
              <option value="teaching">老師教學</option>
              <option value="schedule">課程安排</option>
              <option value="system">系統功能</option>
              <option value="other">其他建議</option>
            </select>
          </div>
          <span v-if="!pfLoading && !pfLoadError" class="tw:self-end tw:pb-3 tw:text-tpl-caption tw:text-tpl-secondary">共 {{ pfTotal }} 筆</span>
        </div>

        <!-- Loading -->
        <div v-if="pfLoading" role="status" class="tw:grid tw:gap-2">
          <p class="tw:text-tpl-body tw:text-tpl-secondary">正在載入家長回饋</p>
          <Skeleton v-for="row in 3" :key="row" aria-hidden="true" class="tw:h-16 tw:motion-reduce:animate-none" />
        </div>

        <Alert v-else-if="pfLoadError" tone="danger" title="無法載入家長回饋" class="tw:text-tpl-body">
          <Button type="button" variant="outline" :class="[control.row, 'tw:mt-2']" @click="pfCategoryInput?.focus({ preventScroll: true }); loadFeedback(pfRequestedPage)">
            重試
          </Button>
        </Alert>

        <!-- Empty -->
        <AtEmpty
          v-else-if="!pfList.length"
          icon="mark_chat_read"
          title="目前沒有家長回饋"
          description="收到家長回饋後，會在這裡顯示。"
        />

        <!-- 列表 -->
        <div v-else class="pf-list">
          <div v-for="fb in pfList" :key="fb.id"
            class="pf-item" :class="{ unread: !fb.is_read }">
            <div class="pf-item-head">
              <div class="pf-item-meta">
                <span class="tw:max-w-full tw:font-semibold tw:[overflow-wrap:anywhere]">{{ fb.student_name }}</span>
                <StatusBadge class="tw:max-w-full tw:whitespace-normal tw:[overflow-wrap:anywhere]">{{ pfCategoryLabel(fb.category) }}</StatusBadge>
                <StatusBadge v-if="!fb.is_read" tone="warning">未讀</StatusBadge>
              </div>
              <time :datetime="fb.created_at" class="tw:text-tpl-caption tw:text-tpl-secondary">{{ fb.created_at?.substring(0, 16).replace('T', ' ') }}</time>
            </div>
            <!-- 星評 -->
            <div v-if="fb.rating" class="pf-stars">
              <span v-for="n in 5" :key="n" class="material-symbols-outlined pf-star"
                :style="{ color: n <= fb.rating ? 'var(--ds-warning)' : 'var(--ds-canvas-soft)' }">star</span>
            </div>
            <!-- 內容 -->
            <p class="tw:m-0 tw:whitespace-pre-wrap tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ fb.content }}</p>
            <!-- 動作 -->
            <div class="pf-actions">
              <Button v-if="!fb.is_read" type="button" variant="outline" :class="control.row" @click="markRead(fb)">標記已讀</Button>
              <StatusBadge v-else tone="success">已處理</StatusBadge>
            </div>
          </div>
        </div>

        <!-- 分頁 -->
        <div v-if="!pfLoading && !pfLoadError && pfLastPage > 1" class="pf-pagination">
          <AtButton shape="rect" size="md" variant="ghost" icon="chevron_left" aria-label="上一頁" :disabled="pfPage <= 1" @click="loadFeedback(pfPage - 1)" />
          <span>{{ pfPage }} / {{ pfLastPage }}</span>
          <AtButton shape="rect" size="md" variant="ghost" icon="chevron_right" aria-label="下一頁" :disabled="pfPage >= pfLastPage" @click="loadFeedback(pfPage + 1)" />
        </div>
      </TabsContent>

      <component
        :is="isSuperAdmin ? TabsContent : 'div'"
        :value="isSuperAdmin ? 'bugs' : undefined"
        class="bugs-tab-panel"
      >
      <!-- Quick filter buttons（意見與建議；篩選狀態而非頁面分頁） -->
      <div class="card quick-filter-card" data-guide="bugs-quick-filter">
        <div
          class="tw:grid tw:grid-cols-2 tw:gap-2 tw:sm:flex tw:sm:flex-wrap"
          :class="{ 'tw:min-[375px]:grid-cols-4': isSuperAdmin }"
          role="group"
          aria-label="意見與建議狀態篩選"
        >
          <Button
            v-for="[value, label] in quickFilters"
            :key="value"
            type="button"
            :variant="quickFilter === value ? 'default' : 'outline'"
            :class="control.row"
            class="tw:h-auto tw:min-h-11 tw:min-w-0 tw:flex-wrap tw:px-2 tw:whitespace-normal tw:sm:px-4"
            :aria-pressed="quickFilter === value"
            @click="setQuickFilter(value)"
          >
            <span class="tw:min-w-0 tw:text-balance">{{ label }}</span>
            <StatusBadge v-if="value === 'all' && unreadCount > 0" tone="danger">
              {{ unreadCount }}<span class="tw:sr-only"> 則未讀</span>
            </StatusBadge>
          </Button>
        </div>
      </div>

      <div class="card controls-card" role="group" aria-label="搜尋與篩選意見與建議" data-guide="bugs-filters">
        <div class="report-field tw:px-4">
          <label for="report-filter-keyword" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">搜尋</label>
          <div class="report-filter-search">
            <input
              id="report-filter-keyword"
              ref="keywordInput"
              v-model="filterKeyword"
              :class="reportFieldControl"
              placeholder="標題、描述、頁面"
              @input="onKeywordInput"
            />
            <Button
              v-if="filterKeyword"
              type="button"
              variant="outline"
              :class="reportIconControl"
              aria-label="清除搜尋"
              @click="filterKeyword = ''; keywordInput?.focus(); onFilterChange()"
            >
              <X aria-hidden="true" />
            </Button>
          </div>
        </div>

        <CollapsibleGroup
          :expanded="advancedFiltersOpen"
          controls="advanced-report-filters"
          toggle-id="advanced-report-filters-toggle"
          toggle-class="tw:min-h-11"
          @toggle="advancedFiltersOpen = !advancedFiltersOpen"
        >
          <template #title>
            進階篩選
            <StatusBadge v-if="advancedFilterCount">{{ advancedFilterCount }} 個條件</StatusBadge>
          </template>
          <template v-if="hasActiveFilters" #actions>
            <Button type="button" variant="ghost" :class="control.row" @click="clearAllFilters">
              清除篩選
            </Button>
          </template>
          <div v-show="advancedFiltersOpen" id="advanced-report-filters" class="report-filter-grid tw:px-4 tw:pt-2 tw:pb-3">
            <div v-if="isSuperAdmin" class="report-field">
              <label for="report-filter-reporter" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">回報者姓名</label>
              <div class="report-filter-search">
                <input
                  id="report-filter-reporter"
                  ref="reporterInput"
                  v-model="filterReporter"
                  :class="reportFieldControl"
                  @input="onKeywordInput"
                />
                <Button
                  v-if="filterReporter"
                  type="button"
                  variant="outline"
                  :class="reportIconControl"
                  aria-label="清除回報者姓名"
                  @click="filterReporter = ''; reporterInput?.focus(); onFilterChange()"
                >
                  <X aria-hidden="true" />
                </Button>
              </div>
            </div>

            <div class="report-field">
              <label for="report-filter-status" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">處理狀態</label>
              <select id="report-filter-status" v-model="filterStatus" :class="reportFieldControl" @change="onFilterChange">
                <option value="">全部狀態</option>
                <option value="new">新提交</option>
                <option value="triaged">已分類</option>
                <option value="in_progress">處理中</option>
                <option value="resolved">已解決</option>
                <option value="closed">已關閉</option>
              </select>
            </div>

            <div class="report-field">
              <label for="report-filter-severity" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">嚴重度</label>
              <select id="report-filter-severity" v-model="filterSeverity" :class="reportFieldControl" @change="onFilterChange">
                <option value="">全部嚴重度</option>
                <option value="critical">嚴重</option>
                <option value="high">高</option>
                <option value="medium">中</option>
                <option value="low">低</option>
              </select>
            </div>

            <div class="report-field">
              <label for="report-filter-sort" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">排序</label>
              <select id="report-filter-sort" v-model="filterSort" :class="reportFieldControl" @change="onFilterChange">
                <option value="">預設順序</option>
                <option value="created_at_desc">最新建立</option>
                <option value="created_at_asc">最舊建立</option>
                <option value="updated_at_desc">最近更新</option>
                <option value="severity_desc">嚴重度優先</option>
              </select>
            </div>

            <div class="report-field">
              <label for="report-filter-date-from" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">建立日期起</label>
              <input id="report-filter-date-from" type="date" v-model="filterDateFrom" :class="reportFieldControl" @change="onFilterChange" />
            </div>

            <div class="report-field">
              <label for="report-filter-date-to" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">建立日期迄</label>
              <input id="report-filter-date-to" type="date" v-model="filterDateTo" :class="reportFieldControl" @change="onFilterChange" />
            </div>

            <div class="report-field">
              <label for="report-filter-per-page" class="tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">每頁筆數</label>
              <select id="report-filter-per-page" v-model.number="perPage" :class="reportFieldControl" @change="onFilterChange">
                <option :value="20">20 筆</option>
                <option :value="50">50 筆</option>
                <option :value="100">100 筆</option>
              </select>
            </div>
          </div>
        </CollapsibleGroup>
      </div>

      <section
        v-if="!isSuperAdmin || pageTab === 'bugs'"
        ref="listCardRef"
        :class="surface.card"
        class="tw:mb-4 tw:scroll-mt-24 tw:p-4 tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
        aria-label="回報列表"
        data-guide="bugs-list"
        tabindex="-1"
      >
        <Alert v-if="listError" tone="danger" title="無法載入意見與建議" class="tw:text-tpl-body">
          <p class="tw:text-tpl-body">{{ listError }}</p>
          <Button type="button" variant="outline" :class="[control.row, 'tw:mt-2']" @click="listCardRef?.focus({ preventScroll: true }); loadBugs()">
            重試
          </Button>
        </Alert>
        <div v-else-if="loading" role="status" aria-label="正在載入意見與建議" class="tw:grid tw:gap-2">
          <p class="tw:text-tpl-body tw:text-tpl-secondary">正在載入意見與建議</p>
          <Skeleton v-for="row in 3" :key="row" aria-hidden="true" class="tw:h-16 tw:motion-reduce:animate-none" />
        </div>
        <div v-else-if="bugs.length === 0" class="tw:rounded-2xl tw:border tw:border-border tw:px-4 tw:py-6 tw:text-center">
          <div role="status" class="tw:grid tw:justify-items-center tw:gap-2">
            <ClipboardList aria-hidden="true" class="tw:size-7 tw:text-tpl-secondary" />
            <p class="tw:text-tpl-body tw:font-semibold">
              {{ hasActiveFilters ? '沒有符合篩選條件的意見與建議' : '目前沒有意見與建議' }}
            </p>
            <p class="tw:text-tpl-caption tw:text-tpl-secondary">
              {{ hasActiveFilters ? '請調整篩選條件，或清除篩選查看全部回報。' : '新的意見與建議會顯示在這裡。' }}
            </p>
          </div>
          <Button v-if="hasActiveFilters" type="button" variant="outline" :class="[control.row, 'tw:mt-3']" @click="clearAllFilters">
            清除篩選
          </Button>
        </div>
        <template v-else>
          <p role="status" class="tw:mb-2 tw:px-3 tw:text-tpl-caption tw:text-tpl-secondary">
            共 {{ total }} 筆，第 {{ currentPage }}/{{ lastPage }} 頁
          </p>
          <ul role="list" class="tw:m-0 tw:list-none tw:divide-y tw:divide-border tw:p-0">
            <li v-for="{ bug, title, pageLabel } in reportRows" :key="bug.id" class="tw:min-w-0">
              <button
                :id="`report-row-${bug.id}`"
                type="button"
                class="bug-item tw:block tw:min-h-11 tw:w-full tw:rounded-md tw:border-0 tw:px-3 tw:py-3 tw:text-left tw:text-foreground tw:transition-colors tw:hover:bg-muted tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:motion-reduce:transition-none"
                :class="activeBug?.id === bug.id ? 'tw:bg-muted' : 'tw:bg-transparent'"
                :aria-current="activeBug?.id === bug.id ? 'true' : undefined"
                @click="selectBug(bug, $event)"
              >
                <span class="bug-title tw:block tw:text-tpl-body tw:font-semibold tw:[overflow-wrap:anywhere]">
                  {{ title }}
                </span>
                <span class="tw:mt-1.5 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1 tw:text-tpl-caption tw:text-tpl-secondary">
                  <StatusBadge :tone="reportStatusTones[bug.logged_not_done ? 'logged' : bug.status]">
                    {{ bug.logged_not_done ? '已記錄，還沒做' : statusLabel(bug.status) }}
                  </StatusBadge>
                  <StatusBadge v-if="isUnread(bug)" tone="danger">新動態</StatusBadge>
                  <span v-if="bug.severity">嚴重度 <strong>{{ severityLabel(bug.severity) }}</strong></span>
                  <span v-if="pageLabel" class="tw:[overflow-wrap:anywhere]">{{ pageLabel }}</span>
                  <span v-if="bug.attachments_count > 0" class="tw:inline-flex tw:items-center tw:gap-1">
                    <Paperclip :size="16" aria-hidden="true" />
                    <span>{{ bug.attachments_count }}<span class="tw:sr-only"> 個附件</span></span>
                  </span>
                  <span v-if="bug.comments_count > 0" class="tw:inline-flex tw:items-center tw:gap-1">
                    <MessageSquare :size="16" aria-hidden="true" />
                    <span>{{ bug.comments_count }}<span class="tw:sr-only"> 則留言</span></span>
                  </span>
                  <time v-if="bug.created_at" :datetime="bug.created_at">建立 {{ formatDate(bug.created_at) }}</time>
                  <time v-if="bug.updated_at && bug.updated_at !== bug.created_at" :datetime="bug.updated_at">更新 {{ formatDate(bug.updated_at) }}</time>
                </span>
              </button>
            </li>
          </ul>

          <PaginationRoot
            v-if="lastPage > 1"
            :page="currentPage"
            :total="total"
            :items-per-page="perPage"
            :sibling-count="1"
            show-edges
            aria-label="意見與建議分頁"
            @update:page="goToPage"
          >
            <PaginationList v-slot="{ items }" class="tw:mt-4 tw:flex tw:flex-wrap tw:items-center tw:justify-center tw:gap-2 tw:border-t tw:border-border tw:pt-3">
              <PaginationFirst as-child>
                <Button type="button" variant="outline" :class="pageNumberControl" aria-label="第一頁"><ChevronFirst aria-hidden="true" /></Button>
              </PaginationFirst>
              <PaginationPrev as-child>
                <Button type="button" variant="outline" :class="pageNumberControl" aria-label="上一頁"><ChevronLeft aria-hidden="true" /></Button>
              </PaginationPrev>
              <template v-for="(item, index) in items" :key="item.type === 'page' ? item.value : `ellipsis-${index}`">
                <PaginationListItem v-if="item.type === 'page'" :value="item.value" as-child>
                  <Button
                    type="button"
                    :variant="item.value === currentPage ? 'default' : 'outline'"
                    :class="pageNumberControl"
                    :aria-label="`第 ${item.value} 頁`"
                  >
                    {{ item.value }}
                  </Button>
                </PaginationListItem>
                <PaginationEllipsis v-else :index="index" aria-hidden="true" class="tw:text-tpl-caption tw:text-tpl-secondary">…</PaginationEllipsis>
              </template>
              <PaginationNext as-child>
                <Button type="button" variant="outline" :class="pageNumberControl" aria-label="下一頁"><ChevronRight aria-hidden="true" /></Button>
              </PaginationNext>
              <PaginationLast as-child>
                <Button type="button" variant="outline" :class="pageNumberControl" aria-label="最後一頁"><ChevronLast aria-hidden="true" /></Button>
              </PaginationLast>
            </PaginationList>
          </PaginationRoot>
        </template>
      </section>

      <!-- Bug detail -->
      <div v-if="activeBug" ref="detailCardEl" class="card detail-card">
        <div class="detail-header">
          <h3 ref="detailTitleEl" tabindex="-1">{{ detail?.title || activeBug.title }}</h3>
          <Button type="button" variant="ghost" :class="reportIconControl" aria-label="關閉意見與建議詳情" @click="closeDetail">
            <X aria-hidden="true" />
          </Button>
        </div>

        <div v-if="actionFeedback" class="att-msg bugs-action-feedback" :class="actionFeedback.tone" :role="actionFeedback.tone === 'error' ? 'alert' : 'status'">
          <span>{{ actionFeedback.text }}</span>
          <button type="button" class="btn-sm btn-ghost" @click="actionFeedback = null">關閉</button>
        </div>

        <AtSkeleton v-if="loadingDetail" :rows="5" />
        <AtInlineAlert v-else-if="detailError" tone="danger" title="無法載入意見與建議詳情">
          <p>{{ detailError }}</p>
          <template #action><AtButton shape="rect" size="md" variant="ghost" @click="selectBug(activeBug)">重試</AtButton></template>
        </AtInlineAlert>
        <template v-else-if="detail">
          <!-- Resolved: reporter sees verification prompt; others see read-only banner -->
          <div v-if="detail.status === 'resolved' && isReporter" class="verify-prompt">
            <div class="verify-prompt__icon">🔍</div>
            <div class="verify-prompt__body">
              <strong>請確認問題是否已修好</strong>
              <p>開發者已標記修復完成，請確認後讓此問題正式關閉。</p>
              <div class="verify-prompt__btns">
                <button class="btn-verify-reopen" :disabled="verifying" @click="doReporterVerify('reopened')">
                  ❌ {{ outcomeLabels.reopen }}
                </button>
                <button class="btn-verify-confirm" :disabled="verifying" @click="doReporterVerify('confirmed')">
                  ✅ {{ outcomeLabels.confirm }}
                </button>
              </div>
            </div>
          </div>
          <div v-else-if="detail.status === 'resolved'" class="resolution-banner resolution-banner--resolved">
            <span class="material-symbols-outlined">task_alt</span>
            <div class="resolution-content">
              <strong>已解決（待回報者確認）</strong>
              <span v-if="resolutionNote" class="resolution-note">{{ resolutionNote }}</span>
              <span v-else class="resolution-note resolution-note--empty">等待原始回報者確認後正式關閉。</span>
            </div>
          </div>
          <div v-else-if="productLoop?.logged_not_done" class="resolution-banner resolution-banner--closed">
            <span class="material-symbols-outlined">bookmark</span>
            <div class="resolution-content">
              <strong>已記錄，還沒做</strong>
              <span class="resolution-note">這項建議已收進產品清單，還沒開始做。做好上線時會在這裡通知；想補充直接在下方留言。</span>
            </div>
          </div>
          <div v-else-if="detail.status === 'closed'" class="resolution-banner resolution-banner--closed">
            <span class="material-symbols-outlined">lock</span>
            <div class="resolution-content">
              <strong>已關閉</strong>
              <span v-if="resolutionNote" class="resolution-note">{{ resolutionNote }}</span>
              <span v-else class="resolution-note resolution-note--empty">此問題已關閉，如需重新開啟請聯繫管理員；若是因逾期未回覆而結案，直接在下方留言即可重開。</span>
            </div>
          </div>

          <div class="detail-grid">
            <div><strong>狀態：</strong><span class="status-tag" :class="productLoop?.logged_not_done ? 'logged' : detail.status">{{ productLoop?.logged_not_done ? '已記錄，還沒做' : statusLabel(detail.status) }}</span></div>
            <div><strong>嚴重度：</strong><span class="severity-tag" :class="detail.severity">{{ severityLabel(detail.severity) }}</span></div>
            <div class="tw:col-span-full tw:flex tw:items-baseline tw:sm:col-span-1">
              <strong class="tw:shrink-0">回報者：</strong>
              <span class="tw:truncate" :title="detail.reporter_name">{{ detail.reporter_name }}</span>
            </div>
            <div v-if="detail.page_key"><strong>頁面：</strong>{{ detail.page_key }}</div>
            <div><strong>時間：</strong>{{ formatDate(detail.created_at) }}</div>
          </div>

          <div v-if="isSuperAdmin && productLoop" class="product-loop-card" data-testid="product-loop-card">
            <strong>產品閉環摘要</strong>
            <div><b>語意階段：</b>{{ productLoopPhaseLabel(productLoop.semantic_phase) }}</div>
            <div v-if="productLoop.disposition"><b>定性：</b>{{ dispositionLabel(productLoop.disposition) }}</div>
            <div v-if="productLoop.reporter_feedback_type"><b>回報類型：</b>{{ productLoop.reporter_feedback_type }}</div>
            <div v-if="productLoop.engineering_required !== null">
              <b>需工程：</b>{{ productLoop.engineering_required ? '是' : '否' }}
            </div>
            <div v-if="productLoop.github_issue_url">
              <b>GitHub Issue：</b>
              <a :href="productLoop.github_issue_url" target="_blank" rel="noopener noreferrer">{{ productLoop.github_issue_url }}</a>
            </div>
            <div v-if="productLoop.github_pr_url">
              <b>GitHub PR：</b>
              <a :href="productLoop.github_pr_url" target="_blank" rel="noopener noreferrer">{{ productLoop.github_pr_url }}</a>
            </div>
            <div v-if="productLoop.production_revision">
              <b>Production SHA：</b><code>{{ productLoop.production_revision }}</code>
              <span v-if="productLoop.shipped"> · 已上線證據</span>
            </div>
            <div v-if="productLoop.deploy_run_id"><b>Deploy run：</b>{{ productLoop.deploy_run_id }}</div>
          </div>

          <div class="detail-description">
            <strong>問題描述</strong>
            <p>{{ detail.description }}</p>
          </div>

          <div v-if="isSuperAdmin && triageContext" class="triage-context-card">
            <strong>回報補充（僅處理人員可見）</strong>
            <div v-if="triageContext.feedbackType"><b>回報類型：</b>{{ triageContext.feedbackType }}</div>
            <div v-if="triageContext.occurrenceAt"><b>發生時間：</b>{{ triageContext.occurrenceAt }}<span v-if="triageContext.timeZone">（{{ triageContext.timeZone }}）</span></div>
            <div v-if="triageContext.relatedReference">
              <b>相關資料：</b>
              <a v-if="relatedCourseUrl" :href="relatedCourseUrl" target="_blank" rel="noopener noreferrer">開啟課程</a>
              {{ triageContext.relatedReference }}
            </div>
            <div v-if="triageContext.buildSha"><b>版本：</b>{{ triageContext.buildSha.slice(0, 10) }}</div>
            <div v-if="triageContext.recentApiFailures"><b>最近失敗請求：</b>{{ triageContext.recentApiFailures.join('；') }}</div>
            <div v-if="triageContext.recentClicks"><b>最近按過：</b>{{ triageContext.recentClicks.join(' → ') }}</div>
            <div v-if="triageContext.recentMessages"><b>畫面訊息：</b>{{ triageContext.recentMessages.join('；') }}</div>
            <div v-if="triageContext.screenSize || triageContext.timeZone">
              <b>裝置：</b>{{ triageContext.screenSize || '未知尺寸' }}<span v-if="triageContext.timeZone"> · {{ triageContext.timeZone }}</span>
            </div>
          </div>

          <!-- 回覆／留言：移到描述下方、截圖與歷程之上，讓回報者（多為手機）
               點開即可讀開發者回覆，免往下長滑（in-app 166）。 -->
          <div v-if="isSuperAdmin && detail.safety_hold" class="evidence-hint" role="status" data-testid="safety-hold">
            這則回報的用字像是要求改金額、權限或資料，系統已暫停自動回覆，等你確認。看過內容沒問題，就解除鎖定，後續由系統代為回覆。
            <button class="btn-sm btn-primary" @click="releaseSafetyHold">我看過了，解除鎖定</button>
          </div>

          <div class="comments-section">
            <strong>留言（{{ detail.comments?.length || 0 }}）</strong>
            <div v-for="c in detail.comments" :key="c.id" class="comment-item" :class="{ internal: c.is_internal_note }">
              <div class="comment-header">
                <span class="comment-author">{{ c.author_name }}</span>
                <span v-if="c.origin === 'support'" class="comment-time" data-testid="support-comment-origin">支援回覆</span>
                <span class="comment-time">{{ formatDate(c.created_at) }}</span>
                <StatusBadge v-if="c.is_internal_note" tone="warning">內部</StatusBadge>
                <button
                  v-if="isSuperAdmin"
                  class="btn-sm btn-ghost"
                  :disabled="isUpdatingCommentVisibility(c.id)"
                  @click="toggleCommentVisibility(c)"
                >
                  {{ c.is_internal_note ? '給回報者看' : '設為內部' }}
                </button>
              </div>
              <div class="comment-body">{{ c.is_internal_note && SAFETY_RELEASE_PATTERN.test(c.body) ? '已確認內容沒問題，解除安全鎖定。' : c.body }}</div>
            </div>

            <div class="comment-form">
              <label for="report-comment-draft" class="tw:sr-only">留言內容</label>
              <Textarea
                id="report-comment-draft"
                v-model="newComment"
                placeholder="輸入留言..."
                rows="3"
                class="tw:field-sizing-fixed tw:min-h-24 tw:resize-y tw:text-tpl-body tw:md:text-tpl-body"
                :aria-describedby="replyHasPlaceholder ? 'report-comment-draft-hint' : undefined"
              />
              <div class="comment-form-actions">
                <label v-if="isSuperAdmin" class="checkbox-label">
                  <input type="checkbox" v-model="commentIsInternal" /> 內部備註（回報者不可見）
                </label>
                <Button type="button" :class="[control.row, 'tw:ml-auto']" :disabled="!newComment.trim() || replyHasPlaceholder" @click="doAddComment">送出</Button>
              </div>
              <div v-if="replyHasPlaceholder" id="report-comment-draft-hint" class="tw:text-tpl-caption tw:text-tpl-secondary" role="status">請先把「{{ RESOLVE_REPLY_PLACEHOLDER }}」改成實際修了什麼，再送出。</div>
            </div>
          </div>

          <div v-if="detail.attachments?.length" class="detail-attachments">
            <strong>截圖／附件（{{ detail.attachments.length }}）</strong>
            <div class="attachment-grid">
              <BugReportAttachment v-for="(attachment, index) in detail.attachments" :key="attachment.url" :attachment="attachment" :index="index" />
            </div>
          </div>

          <section v-if="isSuperAdmin" class="admin-actions" aria-label="更新回報狀態">
            <div class="report-status-grid">
              <div class="report-field">
                <label for="report-status-next" class="tw:text-tpl-caption tw:font-semibold">更新狀態</label>
                <select id="report-status-next" v-model="newStatus" :class="reportFieldControl">
                  <option value="">請選擇</option>
                  <option v-for="s in allowedTransitions" :key="s" :value="s">{{ statusLabel(s) }}</option>
                </select>
              </div>
              <div class="report-field">
                <label for="report-status-note" class="tw:text-tpl-caption tw:font-semibold">狀態備註（選填）</label>
                <Input id="report-status-note" v-model="statusNote" :class="statusTextControl" />
              </div>
              <template v-if="newStatus === 'resolved'">
                <div class="report-field">
                  <label for="report-status-sha" class="tw:text-tpl-caption tw:font-semibold">正式站版本 SHA（必填）</label>
                  <Input
                    id="report-status-sha"
                    v-model="productionRevision"
                    :class="statusTextControl"
                    aria-required="true"
                    aria-describedby="report-status-evidence"
                    autocapitalize="none"
                    spellcheck="false"
                  />
                </div>
                <div class="report-field">
                  <label for="report-status-deploy" class="tw:text-tpl-caption tw:font-semibold">部署執行 ID（選填）</label>
                  <Input id="report-status-deploy" v-model="deployRunId" :class="statusTextControl" inputmode="numeric" />
                </div>
                <div class="report-field">
                  <label for="report-status-pr" class="tw:text-tpl-caption tw:font-semibold">GitHub PR 網址（選填）</label>
                  <Input id="report-status-pr" v-model="githubPrUrl" :class="statusTextControl" inputmode="url" />
                </div>
              </template>
              <template v-if="showDispositionFields">
                <div class="report-field">
                  <label for="report-status-disposition" class="tw:text-tpl-caption tw:font-semibold">產品定性</label>
                  <select id="report-status-disposition" v-model="disposition" :class="reportFieldControl">
                    <option value="">選填</option>
                    <option v-for="opt in dispositionOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                  </select>
                </div>
                <div class="report-field">
                  <label for="report-status-issue" class="tw:text-tpl-caption tw:font-semibold">GitHub Issue 網址（選填）</label>
                  <Input id="report-status-issue" v-model="githubIssueUrl" :class="statusTextControl" inputmode="url" />
                </div>
              </template>
            </div>
            <p v-if="newStatus === 'resolved'" id="report-status-evidence" class="tw:mt-3 tw:text-tpl-caption tw:text-tpl-secondary">
              已解決必須附上正式站版本 SHA；這會寫入狀態歷程與證據列，供回報者驗收與稽核。僅合併 PR 不算上線。
              留言框已預填回覆範本：補上修了什麼後先按「送出」，最新一則公開留言要同時寫出「{{ outcomeLabels.confirm }}」與「{{ outcomeLabels.reopen }}」，才能標記已解決。
            </p>
            <p v-else-if="showDispositionFields" class="tw:mt-3 tw:text-tpl-caption tw:text-tpl-secondary">
              建議填寫定性與工程連結，讓閉環摘要可追溯，不依賴聊天記憶。
            </p>
            <div class="tw:mt-3 tw:flex tw:justify-end">
              <Button type="button" :class="control.row" :disabled="!newStatus" @click="doUpdateStatus">更新</Button>
            </div>
          </section>

          <!-- Status logs -->
          <div v-if="detail.status_logs?.length" class="status-log-section">
            <strong>狀態歷程</strong>
            <div v-for="(log, i) in detail.status_logs" :key="i" class="status-log-item">
              <span class="status-tag sm" :class="log.to_status">{{ statusLabel(log.to_status) }}</span>
              <span class="log-meta">{{ log.changed_by_name }} · {{ formatDate(log.created_at) }}</span>
              <span v-if="statusLogDisplayNote(log)" class="log-note">{{ statusLogDisplayNote(log) }}</span>
            </div>
          </div>

        </template>
      </div>

      <!-- Back to top -->
      <transition name="fade">
        <button v-if="showBackToTop" class="back-to-top" @click="scrollToTop" title="回到頂部">
          <span class="material-symbols-outlined">arrow_upward</span>
        </button>
      </transition>
      </component>
    </TabsRoot>
  </main>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { ChevronFirst, ChevronLast, ChevronLeft, ChevronRight, ClipboardList, MessageSquare, Paperclip, X } from 'lucide-vue-next';
import {
  PaginationEllipsis, PaginationFirst, PaginationLast, PaginationList, PaginationListItem, PaginationNext, PaginationPrev, PaginationRoot,
  TabsContent, TabsList, TabsRoot, TabsTrigger,
} from 'reka-ui';
import BugReportAttachment from '../components/BugReportAttachment.vue';
import AtButton from '../components/design-system/AtButton.vue';
import AtEmpty from '../components/design-system/AtEmpty.vue';
import AtInlineAlert from '../components/design-system/AtInlineAlert.vue';
import AtSkeleton from '../components/design-system/AtSkeleton.vue';
import { Alert } from '../components/ui/alert';
import { Button } from '../components/ui/button';
import { Input } from '../components/ui/input';
import { Skeleton } from '../components/ui/skeleton';
import { Textarea } from '../components/ui/textarea';
import { CollapsibleGroup, PageHeader, StatusBadge, control, pageShell, pageTabs, surface } from '../components/ui/page';
import { isCurrentListRequest } from '../lib/listRefreshState.js';
import { cn } from '../lib/utils';
import {
  fetchBugReports, fetchBugDetail, addBugComment,
  updateBugStatus, updateBugCommentVisibility, reporterVerifyBug,
  getToken,
} from '../lib/bugReportsApi';
import { RESOLVE_REPLY_PLACEHOLDER, buildResolveReplyTemplate, hasResolveReplyPlaceholder, resolveOutcomeLabels, shouldPrefillResolveReply } from '../lib/bugResolveReply';
import { bugListDisplay, parseBugReportClientInfo, PRODUCT_DISPOSITION_OPTIONS, dispositionLabel, productLoopPhaseLabel, statusLogDisplayNote } from '../lib/bugReportContext';
import { reportCourseFocusUrl } from '../lib/appNavigationHistory.js';
import { getNavigationGroups, getTodoPages, getToolbarItems } from '../lib/navigationRegistry';
import { getParentFeedbackList, getParentFeedbackUnreadCount, markParentFeedbackRead } from '../api';

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  userRole: { type: String, default: '' },
  focusBugId: { type: [Number, String], default: null },
});

const bugs = ref([]);
const PAGE_LABELS = Object.fromEntries(
  ['director', 'teacher'].flatMap((role) => [...getNavigationGroups(role).flatMap((g) => g.items.flatMap((i) => i.tabs || [i])), ...getToolbarItems(role), ...getTodoPages(role)].map((t) => [t.page, t.label])),
);
const reportStatusTones = { logged: 'warning', triaged: 'warning', resolved: 'success' };
const activeBug = ref(null);
const detailCardEl = ref(null);
const detailTitleEl = ref(null);
const detail = ref(null);
const loading = ref(false);
const loadingDetail = ref(false);
const listError = ref('');
const detailError = ref('');

// Reporters default to 'all' so they see progress on their submitted bugs.
// Super-admins default to 'pending' because they need an action queue.
const quickFilter = ref('pending'); // recalculated in onMounted after isSuperAdmin is known
const filterStatus = ref('');
const filterSeverity = ref('');
const filterReporter = ref('');
const filterKeyword = ref('');
const filterSort = ref('');
const filterDateFrom = ref('');
const filterDateTo = ref('');
const perPage = ref(20);
const currentPage = ref(1);
const lastPage = ref(1);
const total = ref(0);

const newStatus = ref('');
const statusNote = ref('');
const productionRevision = ref('');
const deployRunId = ref('');
const disposition = ref('');
const githubIssueUrl = ref('');
const githubPrUrl = ref('');
const newComment = ref('');
const commentIsInternal = ref(false);
// The untouched template must not reach the reporter (#3959); an internal note is not shown to them.
const replyHasPlaceholder = computed(() => !commentIsInternal.value && hasResolveReplyPlaceholder(newComment.value));
const updatingCommentVisibilityIds = ref(new Set());
const actionFeedback = ref(null);
const dispositionOptions = PRODUCT_DISPOSITION_OPTIONS;

// ── Unread tracking ──────────────────────────────────────────────────────
// localStorage key → { [bugId]: ISO timestamp of last view }
const READ_STORAGE_KEY = 'alltrue_bug_read_times';

function getReadTimes() {
  try {
    return JSON.parse(localStorage.getItem(READ_STORAGE_KEY) || '{}');
  } catch { return {}; }
}

function markBugRead(bugId) {
  try {
    const map = getReadTimes();
    map[bugId] = new Date().toISOString();
    localStorage.setItem(READ_STORAGE_KEY, JSON.stringify(map));
  } catch { /* ignore quota errors */ }
}

function isUnread(bug) {
  // For super_admin the unread concept is less relevant (they manage all bugs)
  if (isSuperAdmin.value) return false;
  // Bug has activity after submission (status change, comment, etc.)
  if (!bug.updated_at || bug.updated_at === bug.created_at) return false;
  const map = getReadTimes();
  const lastRead = map[bug.id];
  if (!lastRead) return true; // never viewed while there is activity
  return new Date(bug.updated_at) > new Date(lastRead);
}

const unreadCount = computed(() => bugs.value.filter(isUnread).length);
const reportRows = computed(() => bugs.value.map(bug => ({
  bug,
  ...bugListDisplay(bug, key => PAGE_LABELS[key]),
})));

const showBackToTop = ref(false);
const listCardRef = ref(null);

const advancedFiltersOpen = ref(false);
const keywordInput = ref(null);
const reporterInput = ref(null);
const reportFieldControl = 'tw:block tw:w-full tw:min-h-11 tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2 tw:text-tpl-body tw:text-foreground tw:placeholder:text-muted-foreground tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const reportIconControl = 'tw:size-11 tw:shrink-0 tw:px-0 tw:shadow-none';
const statusTextControl = 'tw:h-11 tw:bg-background tw:text-tpl-body tw:md:text-tpl-body';
const pageNumberControl = [control.row, 'tw:h-auto tw:min-h-11 tw:min-w-11 tw:px-2'];
let debounceTimer = null;
let listRequestId = 0;
let detailRequestId = 0;
let detailSessionId = 0;
let lastFocusedBugId = null;

const isSuperAdmin = computed(() => props.userRole === 'super_admin');
const quickFilters = computed(() => isSuperAdmin.value
  ? [['pending', '待處理'], ['all', '全部'], ['logged', '已記錄未做'], ['closed', '已關閉']]
  : [['all', '全部'], ['pending', '處理中'], ['resolved', '已解決'], ['logged', '已記錄未做'], ['closed', '已關閉']]);

const currentUserId = computed(() => {
  try {
    const s = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
    return s?.user?.id ? Number(s.user.id) : null;
  } catch { return null; }
});
const isReporter = computed(() =>
  detail.value?.reporter_user_id != null
  && currentUserId.value != null
  && Number(detail.value.reporter_user_id) === currentUserId.value
);
const verifying = ref(false);

async function doReporterVerify(verdict) {
  const scope = captureDetailScope();
  if (verifying.value || !scope.bug || !detail.value) return;
  verifying.value = true;
  try {
    const res = await reporterVerifyBug(scope.bug.id, verdict, '', scope.branchId);
    if (!isCurrentDetailScope(scope)) return;
    detail.value = { ...detail.value, status: res.new_status };
    actionFeedback.value = { tone: 'success', text: verdict === 'confirmed' ? '已確認問題修復。' : '已重新開啟此問題，開發者會繼續處理。' };
    await loadBugs();
  } catch (e) {
    if (isCurrentDetailScope(scope)) {
      actionFeedback.value = { tone: 'error', text: e.message || '操作失敗，請重試。' };
    }
  } finally {
    verifying.value = false;
  }
}

// ─── 頁面層級 Tab（super_admin：意見與建議 / 家長回饋）──────────────
const pageTab = ref('bugs');
const reportTabClass = 'tw:h-auto tw:min-h-11 tw:min-w-0 tw:flex-wrap tw:justify-center tw:gap-2 tw:whitespace-normal tw:py-1';

// ─── 家長回饋列表狀態 ─────────────────────────────────────────────
const pfList = ref([]);
const pfLoading = ref(false);
const pfLoadError = ref(false);
const pfTotal = ref(0);
const pfPage = ref(1);
const pfRequestedPage = ref(1);
const pfLastPage = ref(1);
const pfUnreadCount = ref(0);
const pfCategoryFilter = ref('');
const pfCategoryInput = ref(null);
let pfListRequestId = 0;
let pfUnreadRequestId = 0;

const pfCategoryLabel = (cat) => {
  const map = { teaching: '老師教學', schedule: '課程安排', system: '系統功能', other: '其他建議' };
  return map[cat] || cat;
};

async function loadFeedback(page = 1) {
  const campusId = props.branchId;
  if (!isSuperAdmin.value || campusId == null) return;
  const requestId = ++pfListRequestId;
  const category = pfCategoryFilter.value;
  const isCurrent = () => isCurrentListRequest(requestId, pfListRequestId)
    && isSuperAdmin.value && campusId === props.branchId && category === pfCategoryFilter.value;
  pfRequestedPage.value = page;
  pfLoadError.value = false;
  pfLoading.value = true;
  try {
    const token = getToken() || '';
    const res = await getParentFeedbackList(token, { campusId, category, page });
    if (!isCurrent()) return;
    pfList.value = res.data || [];
    pfTotal.value = res.total || 0;
    pfPage.value = res.current_page || 1;
    pfLastPage.value = res.last_page || 1;
  } catch {
    if (isCurrent()) pfLoadError.value = true;
  } finally {
    if (isCurrent()) pfLoading.value = false;
  }
}

async function loadPfUnreadCount() {
  const campusId = props.branchId;
  if (!isSuperAdmin.value || campusId == null) return;
  const requestId = ++pfUnreadRequestId;
  const isCurrent = () => isCurrentListRequest(requestId, pfUnreadRequestId)
    && isSuperAdmin.value && campusId === props.branchId;
  try {
    const unreadCount = await getParentFeedbackUnreadCount(getToken() || '', campusId);
    if (isCurrent()) pfUnreadCount.value = unreadCount;
  } catch (error) {
    if (isCurrent()) console.error('Load unread parent feedback count failed:', error);
  }
}

function selectPageTab(tab) {
  if (tab === pageTab.value) return;
  pageTab.value = tab;
  if (tab === 'feedback') {
    pfUnreadRequestId += 1;
    pfUnreadCount.value = 0;
    loadFeedback(1);
  }
}

async function markRead(fb) {
  try {
    const token = getToken() || '';
    await markParentFeedbackRead(token, fb.id);
    fb.is_read = true;
  } catch (e) {
    console.error('Mark read failed:', e);
  }
}

watch(pfCategoryFilter, () => loadFeedback(1));

// The most recent status_log note when a bug reaches resolved/closed — shown in banner
const resolutionNote = computed(() => {
  if (!detail.value?.status_logs?.length) return '';
  const terminal = ['resolved', 'closed'];
  const log = [...detail.value.status_logs]
    .reverse()
    .find(l => terminal.includes(l.to_status));
  if (log?.to_status === 'closed' && String(log.note || '').includes('closed_by_timeout')) {
    return '因逾期未回覆而結案；直接在下方留言即可重開。';
  }
  return statusLogDisplayNote(log);
});

const triageContext = computed(() => parseBugReportClientInfo(detail.value?.client_info));
const relatedCourseUrl = computed(() => reportCourseFocusUrl(window.location.href, triageContext.value?.relatedReference));
const productLoop = computed(() => detail.value?.product_loop || null);
// GitHub #3750: choosing 已解決 pre-fills a public reply that names both reporter outcomes.
// The phrases come from the running backend (detail.resolve_reply_outcomes), never a local copy.
const outcomeLabels = computed(() => resolveOutcomeLabels(detail.value?.resolve_reply_outcomes));
watch(newStatus, (next) => {
  const serverOutcomes = detail.value?.resolve_reply_outcomes;
  if (!shouldPrefillResolveReply(next, newComment.value, serverOutcomes)) return;
  newComment.value = buildResolveReplyTemplate(serverOutcomes);
  commentIsInternal.value = false;
});

const showDispositionFields = computed(() => {
  return ['triaged', 'in_progress', 'closed', 'resolved'].includes(newStatus.value);
});

const pageTitle = computed(() => {
  if (isSuperAdmin.value) return '意見與建議（處理中心）';
  return '我的意見與建議';
});
const pageDesc = computed(() => {
  if (isSuperAdmin.value) {
    return '檢視各校區回報並更新狀態（僅超級管理員可處理）';
  }
  return '僅顯示你本人提交的問題與處理進度';
});

const advancedFilterCount = computed(() => [
  filterStatus.value, filterSeverity.value, filterReporter.value,
  filterSort.value, filterDateFrom.value, filterDateTo.value,
].filter(Boolean).length);
const hasActiveFilters = computed(() => Boolean(filterKeyword.value || advancedFilterCount.value));

const TRANSITIONS = {
  new: ['triaged', 'in_progress', 'closed'],
  triaged: ['in_progress', 'closed'],
  in_progress: ['resolved', 'closed'],
  resolved: ['in_progress', 'closed'],
  closed: ['in_progress'],
};

const allowedTransitions = computed(() => {
  if (!detail.value) return [];
  return TRANSITIONS[detail.value.status] || [];
});

function setQuickFilter(mode) {
  clearTimeout(debounceTimer);
  quickFilter.value = mode;
  filterStatus.value = '';
  currentPage.value = 1;
  loadBugs();
}

function onFilterChange() {
  clearTimeout(debounceTimer);
  quickFilter.value = '';
  currentPage.value = 1;
  loadBugs();
}

function onKeywordInput() {
  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(onFilterChange, 400);
}

function clearAllFilters() {
  clearTimeout(debounceTimer);
  document.getElementById('advanced-report-filters-toggle')?.focus();
  filterStatus.value = '';
  filterSeverity.value = '';
  filterReporter.value = '';
  filterKeyword.value = '';
  filterSort.value = '';
  filterDateFrom.value = '';
  filterDateTo.value = '';
  quickFilter.value = isSuperAdmin.value ? 'pending' : 'all';
  currentPage.value = 1;
  loadBugs();
}

function goToPage(p) {
  if (p < 1 || p > lastPage.value || p === currentPage.value) return;
  currentPage.value = p;
  loadBugs();
  nextTick(() => {
    listCardRef.value?.focus({ preventScroll: true });
    listCardRef.value?.scrollIntoView({ block: 'start' });
  });
}

onMounted(() => {
  quickFilter.value = isSuperAdmin.value ? 'pending' : 'all';
  loadBugs();
  loadPfUnreadCount();
  window.addEventListener('scroll', handleScroll);
});

onBeforeUnmount(() => {
  window.removeEventListener('scroll', handleScroll);
  clearTimeout(debounceTimer);
  listRequestId += 1;
  detailRequestId += 1;
  detailSessionId += 1;
  pfListRequestId += 1;
  pfUnreadRequestId += 1;
});

watch(() => props.branchId, () => {
  resetDetail();
  currentPage.value = 1;
  loadBugs();

  if (!isSuperAdmin.value) return;
  pfListRequestId += 1;
  pfUnreadRequestId += 1;
  pfList.value = [];
  pfLoading.value = false;
  pfLoadError.value = false;
  pfTotal.value = 0;
  pfPage.value = 1;
  pfRequestedPage.value = 1;
  pfLastPage.value = 1;
  pfUnreadCount.value = 0;
  if (pageTab.value === 'feedback') loadFeedback(1);
  else loadPfUnreadCount();
});

watch(() => props.focusBugId, (nextId) => {
  if (!nextId) {
    lastFocusedBugId = null;
    return;
  }
  if (String(nextId) === lastFocusedBugId) return;
  // Not on the loaded page (e.g. an older report): open it by id anyway.
  const requestedBug = bugs.value.find((bug) => String(bug.id) === String(nextId)) || { id: Number(nextId) };
  lastFocusedBugId = String(nextId);
  selectBug(requestedBug);
});

function buildStatusFilter() {
  if (filterStatus.value) return filterStatus.value;
  if (quickFilter.value === 'pending') return 'new,triaged,in_progress';
  if (quickFilter.value === 'resolved') return 'resolved,closed';
  if (quickFilter.value === 'closed') return 'closed';
  if (quickFilter.value === 'logged') return 'logged';
  return ''; // 'all' → no filter
}

function bugLoadErrorMessage(e, fallback) {
  const msg = e?.message || '';
  if (msg.includes('401') || msg.toLowerCase().includes('unauthorized')) {
    return '登入已過期，請重新整理頁面後再試';
  }
  if (msg.includes('403')) {
    return '沒有權限查看此內容，請確認分校設定';
  }
  return fallback;
}

async function loadBugs() {
  const requestId = ++listRequestId;
  const branchId = props.branchId;
  if (!branchId) {
    loading.value = false;
    return;
  }
  loading.value = true;
  listError.value = '';
  try {
    const filters = {};
    const st = buildStatusFilter();
    if (st) filters.status = st;
    if (filterSeverity.value) filters.severity = filterSeverity.value;
    if (filterReporter.value) filters.reporter = filterReporter.value;
    if (filterKeyword.value) filters.keyword = filterKeyword.value;
    if (filterSort.value) filters.sort = filterSort.value;
    if (filterDateFrom.value) filters.date_from = filterDateFrom.value;
    if (filterDateTo.value) filters.date_to = filterDateTo.value;
    const data = await fetchBugReports(branchId, filters, perPage.value, currentPage.value);
    if (requestId !== listRequestId) return;
    bugs.value = data.data || [];
    currentPage.value = data.current_page || 1;
    lastPage.value = data.last_page || 1;
    total.value = data.total || 0;
    window.dispatchEvent(new CustomEvent('alltrue-refresh-badges'));
    const requestedId = String(props.focusBugId || '');
    if (requestedId && requestedId !== lastFocusedBugId) {
      const requestedBug = bugs.value.find((bug) => String(bug.id) === requestedId) || { id: Number(requestedId) };
      lastFocusedBugId = requestedId;
      await selectBug(requestedBug);
    }
  } catch (e) {
    if (requestId !== listRequestId) return;
    console.error('[Bugs] loadBugs:', e);
    listError.value = bugLoadErrorMessage(e, '無法載入意見與建議，請稍後再試');
    bugs.value = [];
  } finally {
    if (requestId === listRequestId) loading.value = false;
  }
}

function captureDetailScope() {
  return { bug: activeBug.value, branchId: props.branchId, sessionId: detailSessionId };
}

function isCurrentDetailScope(scope) {
  return scope.sessionId === detailSessionId
    && scope.branchId === props.branchId
    && scope.bug?.id === activeBug.value?.id;
}

function resetDetail() {
  detailRequestId += 1;
  detailSessionId += 1;
  activeBug.value = null;
  detail.value = null;
  detailError.value = '';
  loadingDetail.value = false;
}

function closeDetail() {
  const rowId = `report-row-${activeBug.value?.id}`;
  resetDetail();
  const closedSessionId = detailSessionId;
  nextTick(() => {
    const list = listCardRef.value;
    if (detailSessionId !== closedSessionId || !list) return;
    const row = document.getElementById(rowId);
    const target = list.contains(row) ? row : list;
    target?.focus();
  });
}

async function selectBug(bug, event = null, { keepActionForm = false, keepDraft = false } = {}) {
  if (!bug) return;
  const requestId = ++detailRequestId;
  // Keyboard activation should move the screen-reader cursor into the loaded
  // detail; mouse users keep their pointer context in the list.
  const focusDetail = event?.detail === 0;
  const changedReport = activeBug.value?.id !== bug.id;
  if (changedReport || event) detailSessionId += 1;
  if (changedReport) detail.value = null;
  activeBug.value = bug;
  loadingDetail.value = true;
  detailError.value = '';
  // Refreshing after a reply keeps the pending status form (e.g. the resolve SHA) so staff can
  // send the reply and then resolve without re-entering evidence (GitHub #3750).
  if (!keepActionForm) {
    newStatus.value = '';
    statusNote.value = '';
    productionRevision.value = '';
    deployRunId.value = '';
    disposition.value = '';
    githubIssueUrl.value = '';
    githubPrUrl.value = '';
  }
  if (!keepDraft) newComment.value = '';
  actionFeedback.value = null;
  // 手機單欄時 detail 排在長列表之後，選取後要滑過整個列表才看到詳情（in-app 166）。
  // 窄螢幕選取後把詳情捲入視野；桌面（list/detail 並排）不干擾。
  if (typeof window !== 'undefined' && window.matchMedia?.('(max-width: 720px)').matches) {
    await nextTick();
    if (requestId !== detailRequestId) return;
    detailCardEl.value?.scrollIntoView({ block: 'start' });
  }
  try {
    const nextDetail = await fetchBugDetail(bug.id);
    if (requestId !== detailRequestId) return;
    detail.value = nextDetail;
    // Mark as read so unread dot clears after opening
    markBugRead(bug.id);
  } catch (e) {
    if (requestId !== detailRequestId) return;
    console.error('[Bugs] fetchDetail:', e);
    detail.value = null;
    detailError.value = bugLoadErrorMessage(e, '無法載入詳情，請稍後再試');
  } finally {
    if (requestId === detailRequestId) {
      loadingDetail.value = false;
      window.dispatchEvent(new CustomEvent('alltrue-refresh-badges'));
      if (focusDetail) {
        await nextTick();
        if (requestId === detailRequestId) detailTitleEl.value?.focus({ preventScroll: true });
      }
    }
  }
}

async function doUpdateStatus() {
  const scope = captureDetailScope();
  if (!newStatus.value || !scope.bug) return;
  try {
    await updateBugStatus(scope.bug.id, newStatus.value, statusNote.value || null, {
      production_revision: productionRevision.value.trim() || null,
      deploy_run_id: deployRunId.value.trim() || null,
      disposition: disposition.value || null,
      github_issue_url: githubIssueUrl.value.trim() || null,
      github_pr_url: githubPrUrl.value.trim() || null,
    });
    if (!isCurrentDetailScope(scope)) return;
    await selectBug(scope.bug, null, { keepDraft: true });
    if (!isCurrentDetailScope(scope)) return;
    actionFeedback.value = { tone: 'success', text: '狀態已更新。' };
    loadBugs();
  } catch (e) {
    if (isCurrentDetailScope(scope)) actionFeedback.value = { tone: 'error', text: '更新失敗：' + e.message };
  }
}

async function doAddComment() {
  const scope = captureDetailScope();
  const submittedDraft = newComment.value;
  const submittedAsInternal = commentIsInternal.value;
  if (!submittedDraft.trim() || !scope.bug || replyHasPlaceholder.value) return;
  try {
    await addBugComment(scope.bug.id, submittedDraft.trim(), submittedAsInternal);
    if (!isCurrentDetailScope(scope)) return;
    if (newComment.value === submittedDraft && commentIsInternal.value === submittedAsInternal) {
      newComment.value = '';
      commentIsInternal.value = false;
    }
    await selectBug(scope.bug, null, { keepActionForm: true, keepDraft: true });
    if (isCurrentDetailScope(scope)) loadBugs();
  } catch (e) {
    if (isCurrentDetailScope(scope)) actionFeedback.value = { tone: 'error', text: '留言失敗：' + e.message };
  }
}

// Must match InappSafetyHold::RELEASE_PATTERN: an internal note of this shape lets automation reply again. The number is the last
// comment shown on this screen, so a comment that arrives before the click is still screened.
const SAFETY_RELEASE_PATTERN = /^\[safety_release:\d{1,18}\]$/;
async function releaseSafetyHold() {
  const scope = captureDetailScope();
  if (!scope.bug) return;
  try {
    const seen = Math.max(0, ...(detail.value?.comments || []).map((c) => Number(c.id) || 0));
    await addBugComment(scope.bug.id, `[safety_release:${seen}]`, true);
    if (isCurrentDetailScope(scope)) await selectBug(scope.bug, null, { keepActionForm: true, keepDraft: true });
  } catch (e) {
    if (isCurrentDetailScope(scope)) actionFeedback.value = { tone: 'error', text: '解除鎖定失敗：' + e.message };
  }
}

function isUpdatingCommentVisibility(commentId) {
  return updatingCommentVisibilityIds.value.has(commentId);
}

async function toggleCommentVisibility(comment) {
  const scope = captureDetailScope();
  if (!scope.bug) return;
  const nextValue = !Boolean(comment?.is_internal_note);
  updatingCommentVisibilityIds.value.add(comment.id);
  try {
    await updateBugCommentVisibility(scope.bug.id, comment.id, nextValue);
    if (isCurrentDetailScope(scope)) await selectBug(scope.bug, null, { keepDraft: true });
  } catch (e) {
    if (isCurrentDetailScope(scope)) actionFeedback.value = { tone: 'error', text: '更新留言可見性失敗：' + e.message };
  } finally {
    updatingCommentVisibilityIds.value.delete(comment.id);
  }
}

function handleScroll() {
  showBackToTop.value = window.scrollY > 400;
}

function scrollToTop() {
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function statusLabel(s) {
  return { new: '新提交', triaged: '已分類', in_progress: '處理中', resolved: '已解決', closed: '已關閉' }[s] || s;
}

function severityLabel(s) {
  return { low: '低', medium: '中', high: '高', critical: '嚴重' }[s] || s;
}

function formatDate(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  return d.toLocaleDateString('zh-TW', { month: 'numeric', day: 'numeric' }) +
    ' ' + d.toLocaleTimeString('zh-TW', { hour: '2-digit', minute: '2-digit' });
}
</script>

<style scoped>
.bugs-page :deep(.at-btn) { min-height: 44px; }
.bugs-page button,
.bugs-page select,
.bugs-page input:not([type="checkbox"]),
.bugs-page textarea { min-height: 44px; }

/* ═══ 家長回饋 Admin 列表 ═══ */
.pf-admin-card { padding: 16px; }
.pf-filter-row { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; flex-wrap: wrap; }
.pf-loading { display: flex; align-items: center; gap: 8px; color: var(--ds-ink-mute); padding: 20px 0; }
.pf-empty { text-align: center; padding: 32px 16px; color: var(--ds-ink-mute); }
.pf-empty .material-symbols-outlined { font-size: 40px; display: block; margin: 0 auto 8px; }
.pf-list { display: flex; flex-direction: column; gap: 10px; }
.pf-item {
  border: 1px solid var(--ds-canvas-soft); border-radius: 10px; padding: 14px; background: var(--ds-canvas);
  transition: box-shadow .15s;
}
.pf-item.unread { border-color: var(--ds-ink-mute); background: var(--ds-canvas-soft); }
.pf-item-head { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 8px; margin-bottom: 6px; }
.pf-item-meta { display: flex; min-width: 0; align-items: center; gap: 8px; flex-wrap: wrap; }
.pf-stars { display: flex; gap: 2px; margin-bottom: 6px; }
.pf-star { font-size: 16px; }
.pf-actions { display: flex; align-items: center; margin-top: 10px; }
.pf-btn-read {
  display: flex; align-items: center; gap: 5px;
  background: var(--ds-canvas-soft); color: var(--ds-ink-mute); border: none; border-radius: 8px;
  padding: 6px 14px; font-size: 0.82em; cursor: pointer; font-weight: 600;
  transition: background .15s;
}
.pf-btn-read:hover { background: var(--ds-canvas-soft); }
.pf-btn-read .material-symbols-outlined { font-size: 16px; }
.pf-pagination { display: flex; align-items: center; justify-content: center; gap: 12px; margin-top: 14px; }
.pf-page-btn {
  border: 1px solid var(--ds-canvas-soft); background: var(--ds-canvas); border-radius: 6px;
  padding: 6px 14px; cursor: pointer; font-size: 1em;
}
.pf-page-btn:disabled { opacity: .4; cursor: not-allowed; }
.card { background: var(--card-bg); border-radius: var(--radius); box-shadow: var(--shadow); margin-bottom: 16px; padding: 16px; }
.empty-card { text-align: center; padding: 32px; }

/* Quick filter tabs */
.quick-filter-card { padding: 8px 16px; }

.controls-card { padding: 12px 0 4px; }

.report-filter-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 8.75rem), 1fr));
  gap: 12px;
}

.report-field {
  display: grid;
  min-width: 0;
  gap: 4px;
}

.report-filter-search {
  display: flex;
  min-width: 0;
  gap: 4px;
}

.status-tag {
  display: inline-block; padding: 2px 8px; border-radius: 12px;
  font-size: 11px; font-weight: 600;
}
.status-tag.new { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.status-tag.triaged { background: var(--ds-warning-wash); color: var(--ds-primary-text); }
.status-tag.in_progress { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.status-tag.resolved { background: var(--success-bg); color: var(--success); }
.status-tag.closed { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.status-tag.logged { background: var(--ds-warning-wash); color: var(--ds-primary-text); }
.status-tag.sm { font-size: 10px; padding: 1px 6px; }

.severity-tag { font-size: 13px; font-weight: 600; }
.severity-tag.critical { color: var(--danger); }
.severity-tag.high { color: var(--warning); }
.severity-tag.medium { color: var(--ds-ink-mute); }
.severity-tag.low { color: var(--ds-hairline); }

.loading-box { text-align: center; padding: 24px; color: var(--text-light); }
.empty-box { text-align: center; padding: 32px; color: var(--text-light); }
.empty-icon { font-size: 48px; opacity: 0.3; }

/* Back to top */
.back-to-top {
  position: fixed; bottom: 80px; right: 20px; z-index: 100;
  width: 44px; height: 44px; border-radius: 50%;
  background: var(--primary); color: var(--ds-canvas); border: none;
  box-shadow: 0 2px 12px rgba(0,0,0,.2); cursor: pointer;
  display: flex; align-items: center; justify-content: center;
  transition: all 0.2s;
}
.back-to-top:hover { transform: scale(1.1); }
.back-to-top .material-symbols-outlined { font-size: 24px; }
.fade-enter-active, .fade-leave-active { transition: opacity 0.25s; }
.fade-enter-from, .fade-leave-to { opacity: 0; }

/* Detail */
.detail-card { position: relative; }
.detail-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.detail-header h3 {
  min-width: 0;
  margin: 0;
  font-size: var(--tpl-text-unit);
  line-height: 1.25;
  overflow-wrap: anywhere;
}
.bugs-action-feedback {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin: 12px 0 0;
}

/* Resolution banner */
.resolution-banner {
  display: flex; align-items: flex-start; gap: 12px;
  padding: 14px 16px; border-radius: 10px; margin: 12px 0 4px;
  font-size: 14px;
}
.resolution-banner .material-symbols-outlined { font-size: 24px; flex-shrink: 0; margin-top: 1px; }
.resolution-banner--resolved {
  background: color-mix(in srgb, var(--success, var(--ds-success)) 10%, transparent);
  border: 1.5px solid color-mix(in srgb, var(--success, var(--ds-success)) 35%, transparent);
  color: var(--success, var(--ds-success));
}
.resolution-banner--closed {
  background: var(--ds-canvas-soft); border: 1.5px solid var(--ds-canvas-soft); color: var(--ds-ink-mute);
}
.resolution-content { display: flex; flex-direction: column; gap: 4px; }
.resolution-content strong { font-size: 15px; }
.resolution-note { font-size: 13px; line-height: 1.5; }
.resolution-note--empty { opacity: 0.7; font-style: italic; }

.verify-prompt {
  display: flex; gap: 14px; align-items: flex-start;
  background: var(--ds-warning-wash); border: 1.5px solid var(--ds-warning); border-radius: 10px;
  padding: 14px 16px; margin-bottom: 12px;
}
.verify-prompt__icon { font-size: 24px; flex-shrink: 0; }
.verify-prompt__body { display: flex; flex-direction: column; gap: 6px; flex: 1; }
.verify-prompt__body strong { font-size: 15px; }
.verify-prompt__body p { font-size: 13px; margin: 0; color: var(--ds-warning); }
.verify-prompt__btns { display: flex; gap: 10px; margin-top: 6px; }
.btn-verify-confirm {
  padding: 7px 16px; border-radius: 7px; border: none; cursor: pointer; font-size: 13px; font-weight: 600;
  background: var(--ds-success); color: var(--ds-canvas);
}
.btn-verify-confirm:hover:not(:disabled) { background: var(--ds-success); }
.btn-verify-reopen {
  padding: 7px 16px; border-radius: 7px; border: 1.5px solid var(--ds-danger); cursor: pointer; font-size: 13px; font-weight: 600;
  background: var(--ds-canvas); color: var(--ds-danger);
}
.btn-verify-reopen:hover:not(:disabled) { background: var(--ds-danger-wash); }
.btn-verify-confirm:disabled, .btn-verify-reopen:disabled { opacity: 0.5; cursor: not-allowed; }

.detail-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; margin: 16px 0; font-size: var(--tpl-text-body); overflow-wrap: anywhere; }
.detail-description { margin: 12px 0; }
.detail-description strong { display: block; margin-bottom: 4px; font-size: var(--tpl-text-body); }
.detail-description p {
  background: var(--ds-canvas); padding: 12px; border-radius: 8px;
  font-size: var(--tpl-text-body); line-height: 1.6; white-space: pre-wrap; overflow-wrap: anywhere;
}
.triage-context-card {
  margin: 12px 0; padding: 10px 12px; border: 1px solid var(--border);
  border-radius: 8px; background: var(--ds-canvas-soft); font-size: var(--tpl-text-caption); line-height: 1.6;
  overflow-wrap: anywhere;
}
.triage-context-card > strong { display: block; margin-bottom: 4px; }
.triage-context-card b { font-weight: 600; }
.triage-context-card a { text-decoration: underline; }
.product-loop-card {
  margin: 12px 0; padding: 10px 12px; border: 1px solid var(--border);
  border-radius: 8px; background: var(--ds-canvas); font-size: 13px; line-height: 1.6;
}
.product-loop-card > strong { display: block; margin-bottom: 4px; }
.product-loop-card a { word-break: break-all; }
.product-loop-card code { font-size: 12px; }

.detail-attachments { margin: 16px 0; }
.detail-attachments strong { display: block; margin-bottom: 8px; }
.attachment-grid { display: flex; flex-wrap: wrap; gap: 10px; }


.admin-actions { margin: 16px 0; padding: 12px; background: var(--ds-warning-wash); border-radius: 8px; }
.report-status-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  gap: 12px;
}
.evidence-hint { color: var(--ds-text-secondary); font-size: 12px; line-height: 1.5; }

.btn-sm { padding: 6px 14px; border: none; border-radius: 6px; font-size: 13px; cursor: pointer; }
.btn-sm.btn-primary { background: var(--primary); color: var(--ds-canvas); }
.btn-sm.btn-primary:disabled { opacity: 0.4; cursor: not-allowed; }
.btn-sm.btn-ghost { background: var(--ds-canvas); border: 1px solid var(--border); color: var(--text); padding: 4px 10px; }
.btn-sm.btn-ghost:disabled { opacity: 0.4; cursor: not-allowed; }

.status-log-section { margin: 16px 0; }
.status-log-section strong { display: block; margin-bottom: 8px; }
.status-log-item { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 4px 0; font-size: var(--tpl-text-caption); overflow-wrap: anywhere; }
.log-meta { color: var(--ds-text-secondary); }
.log-note { min-width: 0; color: var(--text); font-style: italic; }

.comments-section { margin-top: 16px; }
.comments-section strong { display: block; margin-bottom: 8px; font-size: var(--tpl-text-body); }
.comment-item { padding: 10px 12px; background: var(--ds-canvas); border-radius: 8px; margin-bottom: 8px; }
.comment-item.internal { background: var(--ds-warning-wash); border-left: 3px solid var(--warning); }
.comment-header { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 4px; }
.comment-author { font-weight: 600; font-size: var(--tpl-text-caption); overflow-wrap: anywhere; }
.comment-time { font-size: var(--tpl-text-caption); color: var(--ds-text-secondary); }
.comment-body { font-size: var(--tpl-text-body); line-height: 1.5; white-space: pre-wrap; overflow-wrap: anywhere; }

.comment-form { margin-top: 12px; }
.comment-form-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 8px; }
.checkbox-label { font-size: var(--tpl-text-caption); min-height: 44px; cursor: pointer; display: flex; align-items: center; gap: 6px; }
</style>
