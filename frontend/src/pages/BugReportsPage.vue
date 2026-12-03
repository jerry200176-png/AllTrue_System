<template>
  <div class="bugs-page">
    <AtPageHeader
      :title="pageTitle"
      :description="pageDesc"
      icon="rate_review"
      data-guide="bugs-header"
    />

    <div v-if="branchId == null" class="card empty-card">
      <AtEmpty
        icon="rate_review"
        title="請先選擇分校"
        description="選擇分校後，這裡會顯示意見與建議及處理進度。"
      />
    </div>

    <template v-else>

      <!-- Super Admin: 頁面層級 Tab（意見與建議 / 家長回饋）-->
      <div v-if="isSuperAdmin" class="bugs-page-tabs" role="tablist" aria-label="意見與建議與家長回饋">
        <AtButton
          id="bugs-tab"
          shape="rect"
          :variant="pageTab === 'bugs' ? 'secondary' : 'ghost'"
          role="tab"
          aria-controls="bugs-panel"
          :aria-selected="pageTab === 'bugs' ? 'true' : 'false'"
          class="bugs-page-tab"
          icon="rate_review"
          @click="pageTab = 'bugs'"
        >意見與建議</AtButton>
        <AtButton
          id="feedback-tab"
          shape="rect"
          :variant="pageTab === 'feedback' ? 'secondary' : 'ghost'"
          role="tab"
          aria-controls="feedback-panel"
          :aria-selected="pageTab === 'feedback' ? 'true' : 'false'"
          class="bugs-page-tab"
          icon="chat"
          @click="switchToFeedbackTab"
        >家長回饋
          <span v-if="pfUnreadCount > 0" class="bugs-page-tab-badge">{{ pfUnreadCount }}</span>
        </AtButton>
      </div>

      <!-- ═══ 家長回饋 Tab（super_admin only）═══ -->
      <div
        v-if="isSuperAdmin && pageTab === 'feedback'"
        id="feedback-panel"
        class="card pf-admin-card"
        role="tabpanel"
        aria-labelledby="feedback-tab"
        tabindex="0"
      >
        <!-- 篩選 -->
        <div class="pf-filter-row">
          <select v-model="pfCategoryFilter" class="pf-select">
            <option value="">全部類型</option>
            <option value="teaching">老師教學</option>
            <option value="schedule">課程安排</option>
            <option value="system">系統功能</option>
            <option value="other">其他建議</option>
          </select>
          <span class="pf-total">共 {{ pfTotal }} 筆</span>
        </div>

        <!-- Loading -->
        <AtSkeleton v-if="pfLoading" :rows="4" />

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
                <span class="pf-student">{{ fb.student_name }}</span>
                <span class="pf-category pf-cat-{{ fb.category }}">{{ pfCategoryLabel(fb.category) }}</span>
                <span v-if="!fb.is_read" class="pf-new-dot">NEW</span>
              </div>
              <div class="pf-item-time">{{ fb.created_at?.substring(0, 16).replace('T', ' ') }}</div>
            </div>
            <!-- 星評 -->
            <div v-if="fb.rating" class="pf-stars">
              <span v-for="n in 5" :key="n" class="material-symbols-outlined pf-star"
                :style="{ color: n <= fb.rating ? 'var(--ds-warning)' : 'var(--ds-canvas-soft)' }">star</span>
            </div>
            <!-- 內容 -->
            <div class="pf-content">{{ fb.content }}</div>
            <!-- 動作 -->
            <div class="pf-actions">
              <AtButton v-if="!fb.is_read" shape="rect" size="md" variant="ghost" icon="done_all" @click="markRead(fb)">標記已讀</AtButton>
              <span v-else class="pf-read-label">
                <span class="material-symbols-outlined">check_circle</span>
                已處理
              </span>
            </div>
          </div>
        </div>

        <!-- 分頁 -->
        <div v-if="pfLastPage > 1" class="pf-pagination">
          <AtButton shape="rect" size="md" variant="ghost" icon="chevron_left" aria-label="上一頁" :disabled="pfPage <= 1" @click="loadFeedback(pfPage - 1)" />
          <span>{{ pfPage }} / {{ pfLastPage }}</span>
          <AtButton shape="rect" size="md" variant="ghost" icon="chevron_right" aria-label="下一頁" :disabled="pfPage >= pfLastPage" @click="loadFeedback(pfPage + 1)" />
        </div>
      </div>

      <div
        v-if="!isSuperAdmin || pageTab === 'bugs'"
        id="bugs-panel"
        class="bugs-tab-panel"
        role="tabpanel"
        :aria-labelledby="isSuperAdmin ? 'bugs-tab' : undefined"
        :aria-label="isSuperAdmin ? undefined : '意見與建議'"
        tabindex="0"
      >
      <!-- Quick filter buttons（意見與建議；篩選狀態而非頁面分頁） -->
      <div class="card quick-filter-card" data-guide="bugs-quick-filter">
        <div class="quick-tabs" role="group" aria-label="意見與建議狀態篩選">
          <!-- Super admin tabs: 待處理 first (their default action queue) -->
          <template v-if="isSuperAdmin">
            <AtButton shape="rect" size="md" :variant="quickFilter === 'pending' ? 'secondary' : 'ghost'" class="quick-tab" :aria-pressed="quickFilter === 'pending' ? 'true' : 'false'" icon="pending_actions" @click="setQuickFilter('pending')">待處理</AtButton>
            <AtButton shape="rect" size="md" :variant="quickFilter === 'all' ? 'secondary' : 'ghost'" class="quick-tab" :aria-pressed="quickFilter === 'all' ? 'true' : 'false'" icon="list" @click="setQuickFilter('all')">全部</AtButton>
            <AtButton shape="rect" size="md" :variant="quickFilter === 'closed' ? 'secondary' : 'ghost'" class="quick-tab" :aria-pressed="quickFilter === 'closed' ? 'true' : 'false'" icon="check_circle" @click="setQuickFilter('closed')">已關閉</AtButton>
          </template>
          <!-- Reporter tabs: 全部 first (see all progress), then filtering by status -->
          <template v-else>
            <AtButton shape="rect" size="md" :variant="quickFilter === 'all' ? 'secondary' : 'ghost'" class="quick-tab" :aria-pressed="quickFilter === 'all' ? 'true' : 'false'" icon="list" @click="setQuickFilter('all')">全部
              <span v-if="unreadCount > 0" class="unread-badge">{{ unreadCount }}</span>
            </AtButton>
            <AtButton shape="rect" size="md" :variant="quickFilter === 'pending' ? 'secondary' : 'ghost'" class="quick-tab" :aria-pressed="quickFilter === 'pending' ? 'true' : 'false'" icon="pending_actions" @click="setQuickFilter('pending')">處理中</AtButton>
            <AtButton shape="rect" size="md" :variant="quickFilter === 'resolved' ? 'secondary' : 'ghost'" class="quick-tab" :aria-pressed="quickFilter === 'resolved' ? 'true' : 'false'" icon="task_alt" @click="setQuickFilter('resolved')">已解決</AtButton>
            <AtButton shape="rect" size="md" :variant="quickFilter === 'closed' ? 'secondary' : 'ghost'" class="quick-tab" :aria-pressed="quickFilter === 'closed' ? 'true' : 'false'" icon="check_circle" @click="setQuickFilter('closed')">已關閉</AtButton>
          </template>
        </div>
      </div>

      <!-- Filters -->
      <div class="card controls-card" data-guide="bugs-filters">
        <!-- Row 1: dropdowns + keyword search -->
        <div class="filter-row filter-row-main">
          <div class="filter-field" :class="{ 'is-active': filterStatus }">
            <span class="filter-icon material-symbols-outlined">flag</span>
            <select v-model="filterStatus" @change="onFilterChange" class="filter-select">
              <option value="">狀態</option>
              <option value="new">新提交</option>
              <option value="triaged">已分類</option>
              <option value="in_progress">處理中</option>
              <option value="resolved">已解決</option>
              <option value="closed">已關閉</option>
            </select>
          </div>

          <div class="filter-field" :class="{ 'is-active': filterSeverity }">
            <span class="filter-icon material-symbols-outlined">warning</span>
            <select v-model="filterSeverity" @change="onFilterChange" class="filter-select">
              <option value="">嚴重度</option>
              <option value="critical">嚴重</option>
              <option value="high">高</option>
              <option value="medium">中</option>
              <option value="low">低</option>
            </select>
          </div>

          <div class="filter-field" :class="{ 'is-active': filterSort }">
            <span class="filter-icon material-symbols-outlined">sort</span>
            <select v-model="filterSort" @change="onFilterChange" class="filter-select">
              <option value="">排序</option>
              <option value="created_at_desc">最新建立</option>
              <option value="created_at_asc">最舊建立</option>
              <option value="updated_at_desc">最近更新</option>
              <option value="severity_desc">嚴重度優先</option>
            </select>
          </div>

          <div class="filter-divider"></div>

          <div class="filter-field filter-field-grow" :class="{ 'is-active': filterKeyword }">
            <span class="filter-icon material-symbols-outlined">search</span>
            <input
              v-model="filterKeyword"
              @input="onKeywordInput"
              placeholder="搜尋標題、描述、頁面…"
              class="filter-input"
            />
            <button v-if="filterKeyword" class="filter-clear-x" @click="filterKeyword = ''; onFilterChange()">
              <span class="material-symbols-outlined">close</span>
            </button>
          </div>

          <div v-if="isSuperAdmin" class="filter-field" :class="{ 'is-active': filterReporter }">
            <span class="filter-icon material-symbols-outlined">person_search</span>
            <input
              v-model="filterReporter"
              @input="onKeywordInput"
              placeholder="回報者姓名"
              class="filter-input filter-input-narrow"
            />
            <button v-if="filterReporter" class="filter-clear-x" @click="filterReporter = ''; onFilterChange()">
              <span class="material-symbols-outlined">close</span>
            </button>
          </div>
        </div>

        <!-- Row 2: date range + per-page + clear -->
        <div class="filter-row filter-row-secondary">
          <div class="filter-date-group" :class="{ 'is-active': filterDateFrom || filterDateTo }">
            <span class="filter-icon material-symbols-outlined">calendar_month</span>
            <input type="date" v-model="filterDateFrom" @change="onFilterChange" class="filter-date" />
            <span class="date-sep">—</span>
            <input type="date" v-model="filterDateTo" @change="onFilterChange" class="filter-date" />
          </div>

          <div class="filter-field filter-field-perpage">
            <span class="filter-icon material-symbols-outlined">format_list_numbered</span>
            <select v-model.number="perPage" @change="onFilterChange" class="filter-select filter-select-sm">
              <option :value="20">20 筆</option>
              <option :value="50">50 筆</option>
              <option :value="100">100 筆</option>
            </select>
          </div>

          <transition name="fade">
            <button v-if="hasActiveFilters" class="btn-clear-all" @click="clearAllFilters">
              <span class="material-symbols-outlined">filter_alt_off</span>
              清除篩選
            </button>
          </transition>
        </div>
      </div>

      <!-- 意見與建議列表（只在主要頁籤顯示）-->
      <div v-if="!isSuperAdmin || pageTab === 'bugs'" class="card" data-guide="bugs-list" ref="listCardRef">
        <AtInlineAlert v-if="listError" tone="danger" title="無法載入意見與建議">
          <p>{{ listError }}</p>
          <template #action><AtButton shape="rect" size="md" variant="ghost" @click="loadBugs">重試</AtButton></template>
        </AtInlineAlert>
        <AtSkeleton v-else-if="loading" :rows="5" />
        <AtEmpty
          v-else-if="!listError && bugs.length === 0"
          icon="check_circle"
          :title="hasActiveFilters ? '沒有符合篩選條件的意見與建議' : '目前沒有意見與建議'"
          :description="hasActiveFilters ? '請調整篩選條件，或清除篩選查看全部回報。' : '新的意見與建議會顯示在這裡。'"
        >
          <template v-if="hasActiveFilters" #action><AtButton shape="rect" size="md" variant="ghost" @click="clearAllFilters">清除篩選</AtButton></template>
        </AtEmpty>
        <template v-else>
          <div class="list-summary">
            共 {{ total }} 筆，第 {{ currentPage }}/{{ lastPage }} 頁
          </div>
          <div class="bug-list">
            <button
              v-for="bug in bugs"
              :key="bug.id"
              type="button"
              class="bug-item"
              :class="{ active: activeBug?.id === bug.id, unread: isUnread(bug) }"
              :aria-current="activeBug?.id === bug.id ? 'true' : undefined"
              @click="selectBug(bug, $event)"
            >
              <span class="severity-dot" :class="bug.severity"></span>
              <span class="bug-item-info">
                <span class="bug-title">
                  {{ listDisplay(bug).title }}
                  <span v-if="listDisplay(bug).pageLabel" class="bug-page-label">{{ listDisplay(bug).pageLabel }}</span>
                  <span v-if="isUnread(bug)" class="unread-dot" title="有新動態"></span>
                </span>
                <span class="bug-meta">
                  <span class="status-tag" :class="bug.status">{{ statusLabel(bug.status) }}</span>
                  <span v-if="isUnread(bug) && !isSuperAdmin" class="new-activity-tag">新動態</span>
                  <span v-if="bug.attachments_count > 0" class="bug-attach-hint" title="含截圖">
                    <span class="material-symbols-outlined">attach_file</span>
                    {{ bug.attachments_count }}
                  </span>
                  <span v-if="bug.comments_count > 0" class="bug-comment-hint" title="有留言">
                    <span class="material-symbols-outlined">chat_bubble</span>
                    {{ bug.comments_count }}
                  </span>
                  <span class="bug-date">{{ formatDate(bug.created_at) }}</span>
                  <span v-if="bug.updated_at && bug.updated_at !== bug.created_at" class="bug-updated" title="最後更新">
                    <span class="material-symbols-outlined">update</span>
                    {{ formatDate(bug.updated_at) }}
                  </span>
                </span>
              </span>
            </button>
          </div>

          <!-- Pagination -->
          <div v-if="lastPage > 1" class="pagination">
            <button class="page-btn" :disabled="currentPage <= 1" @click="goToPage(1)" title="第一頁">
              <span class="material-symbols-outlined">first_page</span>
            </button>
            <button class="page-btn" :disabled="currentPage <= 1" @click="goToPage(currentPage - 1)" title="上一頁">
              <span class="material-symbols-outlined">chevron_left</span>
            </button>
            <template v-for="p in visiblePages" :key="p">
              <span v-if="p === '...'" class="page-ellipsis">…</span>
              <button v-else class="page-btn" :class="{ active: p === currentPage }" @click="goToPage(p)">
                {{ p }}
              </button>
            </template>
            <button class="page-btn" :disabled="currentPage >= lastPage" @click="goToPage(currentPage + 1)" title="下一頁">
              <span class="material-symbols-outlined">chevron_right</span>
            </button>
            <button class="page-btn" :disabled="currentPage >= lastPage" @click="goToPage(lastPage)" title="最後一頁">
              <span class="material-symbols-outlined">last_page</span>
            </button>
          </div>
        </template>
      </div>

      <!-- Bug detail -->
      <div v-if="activeBug" ref="detailCardEl" class="card detail-card">
        <div class="detail-header">
          <h3 ref="detailTitleEl" tabindex="-1">{{ detail?.title || activeBug.title }}</h3>
          <button type="button" class="btn-close-detail" aria-label="關閉意見與建議詳情" title="關閉意見與建議詳情" @click="closeDetail">
            <span class="material-symbols-outlined">close</span>
          </button>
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
          <div v-else-if="detail.status === 'closed'" class="resolution-banner resolution-banner--closed">
            <span class="material-symbols-outlined">lock</span>
            <div class="resolution-content">
              <strong>已關閉</strong>
              <span v-if="resolutionNote" class="resolution-note">{{ resolutionNote }}</span>
              <span v-else class="resolution-note resolution-note--empty">此問題已關閉，如需重新開啟請聯繫管理員；若是因逾期未回覆而結案，直接在下方留言即可重開。</span>
            </div>
          </div>

          <div class="detail-grid">
            <div><strong>狀態：</strong><span class="status-tag" :class="detail.status">{{ statusLabel(detail.status) }}</span></div>
            <div><strong>嚴重度：</strong><span class="severity-tag" :class="detail.severity">{{ severityLabel(detail.severity) }}</span></div>
            <div><strong>回報者：</strong>{{ detail.reporter_name }}</div>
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
                <span v-if="c.is_internal_note" class="internal-tag">內部</span>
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
              <textarea v-model="newComment" placeholder="輸入留言..." rows="2" class="form-textarea"></textarea>
              <div class="comment-form-actions">
                <label v-if="isSuperAdmin" class="checkbox-label">
                  <input type="checkbox" v-model="commentIsInternal" /> 內部備註（回報者不可見）
                </label>
                <button class="btn-sm btn-primary" :disabled="!newComment.trim() || replyHasPlaceholder" @click="doAddComment">送出</button>
              </div>
              <div v-if="replyHasPlaceholder" class="evidence-hint" role="status">請先把「{{ RESOLVE_REPLY_PLACEHOLDER }}」改成實際修了什麼，再送出。</div>
            </div>
          </div>

          <div v-if="detail.attachments?.length" class="detail-attachments">
            <strong>截圖／附件（{{ detail.attachments.length }}）</strong>
            <div class="attachment-grid">
              <Dialog v-for="(attachment, index) in detail.attachments" :key="attachment.id">
                <DialogTrigger as-child>
                  <button type="button" class="attachment-thumb-link" :aria-label="`查看附件 ${index + 1}：${attachment.original_name || '圖片'}`">
                    <img :src="attachment.url" alt="" class="attachment-thumb" loading="lazy" />
                  </button>
                </DialogTrigger>
                <DialogContent :show-close-button="false" :aria-describedby="undefined" class="tw:grid-rows-[auto_minmax(0,1fr)] tw:max-h-[calc(100dvh-env(safe-area-inset-top)-env(safe-area-inset-bottom)-2rem)] tw:sm:max-w-4xl tw:p-3">
                  <div class="tw:flex tw:min-w-0 tw:items-center tw:justify-between tw:gap-3">
                    <DialogTitle class="tw:min-w-0 tw:break-all tw:line-clamp-2">{{ attachment.original_name || `附件 ${index + 1}` }}</DialogTitle>
                    <DialogClose as-child><Button type="button" variant="outline" :class="control.row">返回回報</Button></DialogClose>
                  </div>
                  <img :src="attachment.url" :alt="attachment.original_name || '回報附件圖片'" class="tw:block tw:min-h-0 tw:w-full tw:h-full tw:object-contain" />
                </DialogContent>
              </Dialog>
            </div>
          </div>

          <!-- Super Admin actions -->
          <div v-if="isSuperAdmin" class="admin-actions">
            <div class="action-row">
              <label>更新狀態</label>
              <select v-model="newStatus">
                <option value="">-- 選擇 --</option>
                <option v-for="s in allowedTransitions" :key="s" :value="s">{{ statusLabel(s) }}</option>
              </select>
              <input v-model="statusNote" placeholder="備註（選填）" class="action-input" />
              <template v-if="newStatus === 'resolved'">
                <input v-model="productionRevision" placeholder="Production SHA（必填）" class="action-input action-input-evidence" />
                <input v-model="deployRunId" placeholder="Deploy run ID（選填）" class="action-input action-input-evidence" />
                <input v-model="githubPrUrl" placeholder="GitHub PR URL（選填）" class="action-input action-input-evidence" />
              </template>
              <button class="btn-sm btn-primary" :disabled="!newStatus" @click="doUpdateStatus">更新</button>
            </div>
            <div v-if="showDispositionFields" class="action-row action-row-disposition">
              <label>產品定性</label>
              <select v-model="disposition">
                <option value="">-- 選填 --</option>
                <option v-for="opt in dispositionOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
              </select>
              <input v-model="githubIssueUrl" placeholder="GitHub Issue URL（選填）" class="action-input action-input-evidence" />
            </div>
            <div v-if="newStatus === 'resolved'" class="evidence-hint">
              已解決必須附上正式站版本 SHA；這會寫入狀態歷程與證據列，供回報者驗收與稽核。僅合併 PR 不算上線。
              留言框已預填回覆範本：補上修了什麼後先按「送出」，最新一則公開留言要同時寫出「{{ outcomeLabels.confirm }}」與「{{ outcomeLabels.reopen }}」，才能標記已解決。
            </div>
            <div v-else-if="showDispositionFields" class="evidence-hint">
              建議填寫定性與工程連結，讓閉環摘要可追溯，不依賴聊天記憶。
            </div>
          </div>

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
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { Button } from '../components/ui/button';
import { control } from '../components/ui/page/tones.js';
import { Dialog, DialogClose, DialogContent, DialogTitle, DialogTrigger } from '../components/ui/dialog';
import AtPageHeader from '../components/design-system/AtPageHeader.vue';
import AtButton from '../components/design-system/AtButton.vue';
import AtEmpty from '../components/design-system/AtEmpty.vue';
import AtInlineAlert from '../components/design-system/AtInlineAlert.vue';
import AtSkeleton from '../components/design-system/AtSkeleton.vue';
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
const listDisplay = (bug) => bugListDisplay(bug, (key) => PAGE_LABELS[key]);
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

const showBackToTop = ref(false);
const listCardRef = ref(null);

let debounceTimer = null;
let lastFocusedBugId = null;

const isSuperAdmin = computed(() => props.userRole === 'super_admin');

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
  if (verifying.value || !detail.value) return;
  verifying.value = true;
  try {
    const res = await reporterVerifyBug(detail.value.id, verdict, '', props.branchId);
    detail.value = { ...detail.value, status: res.new_status };
    actionFeedback.value = { tone: 'success', text: verdict === 'confirmed' ? '已確認問題修復。' : '已重新開啟此問題，開發者會繼續處理。' };
    await loadBugs();
  } catch (e) {
    actionFeedback.value = { tone: 'error', text: e.message || '操作失敗，請重試。' };
  } finally {
    verifying.value = false;
  }
}

// ─── 頁面層級 Tab（super_admin：意見與建議 / 家長回饋）──────────────
const pageTab = ref('bugs');

// ─── 家長回饋列表狀態 ─────────────────────────────────────────────
const pfList = ref([]);
const pfLoading = ref(false);
const pfTotal = ref(0);
const pfPage = ref(1);
const pfLastPage = ref(1);
const pfUnreadCount = ref(0);
const pfCategoryFilter = ref('');

const pfCategoryLabel = (cat) => {
  const map = { teaching: '老師教學', schedule: '課程安排', system: '系統功能', other: '其他建議' };
  return map[cat] || cat;
};

async function loadFeedback(page = 1) {
  pfLoading.value = true;
  try {
    const token = getToken() || '';
    const res = await getParentFeedbackList(token, {
      campusId: props.branchId,
      category: pfCategoryFilter.value,
      page,
    });
    pfList.value = res.data || [];
    pfTotal.value = res.total || 0;
    pfPage.value = res.current_page || 1;
    pfLastPage.value = res.last_page || 1;
  } catch (e) {
    console.error('Load parent feedback failed:', e);
  } finally {
    pfLoading.value = false;
  }
}

async function loadPfUnreadCount() {
  if (!isSuperAdmin.value) return;
  const token = getToken() || '';
  pfUnreadCount.value = await getParentFeedbackUnreadCount(token, props.branchId);
}

async function switchToFeedbackTab() {
  pageTab.value = 'feedback';
  await loadFeedback(1);
  pfUnreadCount.value = 0;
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

const hasActiveFilters = computed(() => {
  return filterStatus.value || filterSeverity.value || filterReporter.value
    || filterKeyword.value || filterSort.value || filterDateFrom.value || filterDateTo.value;
});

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

const visiblePages = computed(() => {
  const pages = [];
  const lp = lastPage.value;
  const cp = currentPage.value;
  if (lp <= 7) {
    for (let i = 1; i <= lp; i++) pages.push(i);
    return pages;
  }
  pages.push(1);
  if (cp > 3) pages.push('...');
  const start = Math.max(2, cp - 1);
  const end = Math.min(lp - 1, cp + 1);
  for (let i = start; i <= end; i++) pages.push(i);
  if (cp < lp - 2) pages.push('...');
  pages.push(lp);
  return pages;
});

function setQuickFilter(mode) {
  quickFilter.value = mode;
  filterStatus.value = '';
  currentPage.value = 1;
  loadBugs();
}

function onFilterChange() {
  quickFilter.value = '';
  currentPage.value = 1;
  loadBugs();
}

function onKeywordInput() {
  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => {
    quickFilter.value = '';
    currentPage.value = 1;
    loadBugs();
  }, 400);
}

function clearAllFilters() {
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
    if (listCardRef.value) listCardRef.value.scrollIntoView({ behavior: 'smooth', block: 'start' });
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
});

watch(() => props.branchId, () => {
  activeBug.value = null;
  detail.value = null;
  currentPage.value = 1;
  loadBugs();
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
  if (!props.branchId) return;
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
    const data = await fetchBugReports(props.branchId, filters, perPage.value, currentPage.value);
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
    console.error('[Bugs] loadBugs:', e);
    listError.value = bugLoadErrorMessage(e, '無法載入意見與建議，請稍後再試');
    bugs.value = [];
  } finally {
    loading.value = false;
  }
}

function closeDetail() {
  activeBug.value = null;
  detail.value = null;
  detailError.value = '';
}

async function selectBug(bug, event = null, { keepActionForm = false } = {}) {
  if (!bug) return;
  // Keyboard activation should move the screen-reader cursor into the loaded
  // detail; mouse users keep their pointer context in the list.
  const focusDetail = event?.detail === 0;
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
  newComment.value = '';
  actionFeedback.value = null;
  // 手機單欄時 detail 排在長列表之後，選取後要滑過整個列表才看到詳情（in-app 166）。
  // 窄螢幕選取後把詳情捲入視野；桌面（list/detail 並排）不干擾。
  if (typeof window !== 'undefined' && window.matchMedia?.('(max-width: 720px)').matches) {
    await nextTick();
    detailCardEl.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  try {
    detail.value = await fetchBugDetail(bug.id);
    // Mark as read so unread dot clears after opening
    markBugRead(bug.id);
  } catch (e) {
    console.error('[Bugs] fetchDetail:', e);
    detail.value = null;
    detailError.value = bugLoadErrorMessage(e, '無法載入詳情，請稍後再試');
  } finally {
    loadingDetail.value = false;
    if (focusDetail) {
      await nextTick();
      detailTitleEl.value?.focus({ preventScroll: true });
    }
    window.dispatchEvent(new CustomEvent('alltrue-refresh-badges'));
  }
}

async function doUpdateStatus() {
  if (!newStatus.value || !activeBug.value) return;
  try {
    await updateBugStatus(activeBug.value.id, newStatus.value, statusNote.value || null, {
      production_revision: productionRevision.value.trim() || null,
      deploy_run_id: deployRunId.value.trim() || null,
      disposition: disposition.value || null,
      github_issue_url: githubIssueUrl.value.trim() || null,
      github_pr_url: githubPrUrl.value.trim() || null,
    });
    await selectBug(activeBug.value);
    actionFeedback.value = { tone: 'success', text: '狀態已更新。' };
    loadBugs();
  } catch (e) {
    actionFeedback.value = { tone: 'error', text: '更新失敗：' + e.message };
  }
}

async function doAddComment() {
  if (!newComment.value.trim() || !activeBug.value || replyHasPlaceholder.value) return;
  try {
    await addBugComment(activeBug.value.id, newComment.value.trim(), commentIsInternal.value);
    newComment.value = '';
    commentIsInternal.value = false;
    await selectBug(activeBug.value, null, { keepActionForm: true });
    loadBugs();
  } catch (e) {
    actionFeedback.value = { tone: 'error', text: '留言失敗：' + e.message };
  }
}

// Must match InappSafetyHold::RELEASE_PATTERN: an internal note of this shape lets automation reply again. The number is the last
// comment shown on this screen, so a comment that arrives before the click is still screened.
const SAFETY_RELEASE_PATTERN = /^\[safety_release:\d{1,18}\]$/;
async function releaseSafetyHold() {
  if (!activeBug.value) return;
  try {
    const seen = Math.max(0, ...(detail.value?.comments || []).map((c) => Number(c.id) || 0));
    await addBugComment(activeBug.value.id, `[safety_release:${seen}]`, true);
    await selectBug(activeBug.value, null, { keepActionForm: true });
  } catch (e) {
    actionFeedback.value = { tone: 'error', text: '解除鎖定失敗：' + e.message };
  }
}

function isUpdatingCommentVisibility(commentId) {
  return updatingCommentVisibilityIds.value.has(commentId);
}

async function toggleCommentVisibility(comment) {
  if (!activeBug.value) return;
  const nextValue = !Boolean(comment?.is_internal_note);
  updatingCommentVisibilityIds.value.add(comment.id);
  try {
    await updateBugCommentVisibility(activeBug.value.id, comment.id, nextValue);
    await selectBug(activeBug.value);
  } catch (e) {
    actionFeedback.value = { tone: 'error', text: '更新留言可見性失敗：' + e.message };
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
.bugs-page { padding-bottom: 24px; }
.bugs-page :deep(.at-btn) { min-height: 44px; }
.bugs-page button,
.bugs-page select,
.bugs-page input:not([type="checkbox"]),
.bugs-page textarea { min-height: 44px; }

/* ═══ 頁面 Tab Bar（Bug 回報 / 家長回饋）═══ */
.bugs-page-tabs {
  display: flex; gap: var(--ds-space-2); margin: 0 16px 12px;
}
.bugs-page-tab {
  flex: 1; min-width: 0; font-size: var(--ds-font-size-md);
}
.bugs-page-tab-badge {
  background: var(--ds-danger); color: var(--ds-canvas); border-radius: 10px;
  font-size: 0.72em; padding: 1px 6px; font-weight: 700; min-width: 18px; text-align: center;
}

/* ═══ 家長回饋 Admin 列表 ═══ */
.pf-admin-card { padding: 16px; }
.pf-filter-row { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; flex-wrap: wrap; }
.pf-select {
  border: 1px solid var(--ds-canvas-soft); border-radius: 8px; padding: 7px 12px;
  font-size: 0.88em; outline: none; background: var(--ds-canvas); min-height: 44px;
}
.pf-total { font-size: 0.82em; color: var(--ds-ink-mute); margin-left: auto; }
.pf-loading { display: flex; align-items: center; gap: 8px; color: var(--ds-ink-mute); padding: 20px 0; }
.pf-empty { text-align: center; padding: 32px 16px; color: var(--ds-ink-mute); }
.pf-empty .material-symbols-outlined { font-size: 40px; display: block; margin: 0 auto 8px; }
.pf-list { display: flex; flex-direction: column; gap: 10px; }
.pf-item {
  border: 1px solid var(--ds-canvas-soft); border-radius: 10px; padding: 14px; background: var(--ds-canvas);
  transition: box-shadow .15s;
}
.pf-item.unread { border-color: var(--ds-ink-mute); background: var(--ds-canvas-soft); }
.pf-item-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; margin-bottom: 6px; }
.pf-item-meta { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.pf-student { font-weight: 700; color: var(--ds-ink); font-size: 0.9em; }
.pf-category {
  padding: 2px 10px; border-radius: 10px; font-size: 0.76em; font-weight: 600;
  background: var(--ds-canvas-soft); color: var(--ds-ink-mute);
}
.pf-new-dot {
  background: var(--ds-danger); color: var(--ds-canvas); padding: 1px 7px; border-radius: 8px;
  font-size: 0.7em; font-weight: 700;
}
.pf-item-time { font-size: 0.75em; color: var(--ds-ink-mute); white-space: nowrap; flex-shrink: 0; }
.pf-stars { display: flex; gap: 2px; margin-bottom: 6px; }
.pf-star { font-size: 16px; }
.pf-content { font-size: 0.9em; color: var(--ds-ink); line-height: 1.6; margin-bottom: 10px; }
.pf-actions { display: flex; align-items: center; }
.pf-btn-read {
  display: flex; align-items: center; gap: 5px;
  background: var(--ds-canvas-soft); color: var(--ds-ink-mute); border: none; border-radius: 8px;
  padding: 6px 14px; font-size: 0.82em; cursor: pointer; font-weight: 600;
  transition: background .15s;
}
.pf-btn-read:hover { background: var(--ds-canvas-soft); }
.pf-btn-read .material-symbols-outlined { font-size: 16px; }
.pf-read-label { display: flex; align-items: center; gap: 5px; color: var(--ds-success); font-size: 0.82em; font-weight: 600; }
.pf-read-label .material-symbols-outlined { font-size: 16px; }
.pf-pagination { display: flex; align-items: center; justify-content: center; gap: 12px; margin-top: 14px; }
.pf-page-btn {
  border: 1px solid var(--ds-canvas-soft); background: var(--ds-canvas); border-radius: 6px;
  padding: 6px 14px; cursor: pointer; font-size: 1em;
}
.pf-page-btn:disabled { opacity: .4; cursor: not-allowed; }
.page-header { padding: 16px 24px 8px; }
.page-header h2 { display: flex; align-items: center; gap: 8px; margin: 0; }
.header-icon { font-size: 28px; color: var(--ds-primary-text); }
.page-desc { color: var(--text-light); font-size: 14px; margin-top: 2px; }

.card { background: var(--card-bg); border-radius: var(--radius); box-shadow: var(--shadow); margin: 0 16px 16px; padding: 16px; }
.empty-card { text-align: center; padding: 32px; }

/* Quick filter tabs */
.quick-filter-card { padding: 8px 16px; }
.quick-tabs { display: flex; gap: 4px; flex-wrap: wrap; }
.quick-tab { flex: 0 1 auto; position: relative; }

/* Unread badge on "全部" tab */
.unread-badge {
  display: inline-flex; align-items: center; justify-content: center;
  min-width: 18px; height: 18px; padding: 0 5px;
  background: var(--danger, var(--ds-danger)); color: var(--ds-canvas);
  border-radius: 9px; font-size: 11px; font-weight: 700; line-height: 1;
}

/* ── Filter bar ─────────────────────────────────────────────── */
.controls-card { padding: 12px 16px; }

.filter-row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.filter-row-secondary {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--border);
}

/* Each pill-shaped field wrapper */
.filter-field {
  display: flex;
  align-items: center;
  gap: 4px;
  min-height: 44px;
  padding: 0 10px;
  background: var(--input-bg, var(--ds-canvas));
  border: 1.5px solid var(--border);
  border-radius: 20px;
  transition: border-color 0.15s, box-shadow 0.15s;
  min-width: 0;
}
.filter-field:focus-within {
  border-color: var(--primary);
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary) 15%, transparent);
  background: var(--card-bg);
}
.filter-field.is-active {
  border-color: var(--primary);
  background: color-mix(in srgb, var(--primary) 8%, var(--card-bg));
}
.filter-field-grow { flex: 1; min-width: 180px; }
.filter-field-perpage { min-width: 0; }

.filter-icon {
  font-size: 16px;
  color: var(--text-light);
  flex-shrink: 0;
  pointer-events: none;
}
.filter-field.is-active .filter-icon,
.filter-field:focus-within .filter-icon {
  color: var(--ds-primary-text);
}

.filter-select {
  border: none;
  background: transparent;
  font-size: 13px;
  color: var(--text);
  outline: none;
  cursor: pointer;
  padding: 0;
  min-width: 60px;
}
.filter-select-sm { min-width: 56px; }

.filter-input {
  border: none;
  background: transparent;
  font-size: 13px;
  color: var(--text);
  outline: none;
  flex: 1;
  min-width: 0;
}
.filter-input::placeholder { color: var(--text-light); }
.filter-input-narrow { width: 110px; flex: none; }

.filter-clear-x {
  display: flex;
  align-items: center;
  border: none;
  background: none;
  cursor: pointer;
  color: var(--text-light);
  padding: 0;
  flex-shrink: 0;
}
.filter-clear-x:hover { color: var(--danger, var(--ds-danger)); }
.filter-clear-x .material-symbols-outlined { font-size: 16px; }

.filter-divider {
  width: 1px;
  height: 22px;
  background: var(--border);
  flex-shrink: 0;
  margin: 0 2px;
}

/* Date range group */
.filter-date-group {
  display: flex;
  align-items: center;
  gap: 4px;
  min-height: 44px;
  padding: 0 10px;
  background: var(--input-bg, var(--ds-canvas));
  border: 1.5px solid var(--border);
  border-radius: 20px;
  transition: border-color 0.15s, box-shadow 0.15s;
}
.filter-date-group:focus-within {
  border-color: var(--primary);
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--primary) 15%, transparent);
  background: var(--card-bg);
}
.filter-date-group.is-active {
  border-color: var(--primary);
  background: color-mix(in srgb, var(--primary) 8%, var(--card-bg));
}
.filter-date-group .filter-icon { color: var(--text-light); }
.filter-date-group.is-active .filter-icon { color: var(--ds-primary-text); }

.filter-date {
  border: none;
  background: transparent;
  font-size: 13px;
  color: var(--text);
  outline: none;
  width: 118px;
  cursor: pointer;
}
.date-sep { font-size: 13px; color: var(--text-light); padding: 0 2px; }

/* Clear all button */
.btn-clear-all {
  display: flex;
  align-items: center;
  gap: 5px;
  height: 32px;
  padding: 0 12px;
  border: 1.5px solid var(--border);
  border-radius: 20px;
  background: transparent;
  color: var(--text-light);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  white-space: nowrap;
  margin-left: auto;
  transition: border-color 0.15s, color 0.15s, background 0.15s;
}
.btn-clear-all:hover {
  border-color: var(--danger, var(--ds-danger));
  color: var(--danger, var(--ds-danger));
  background: color-mix(in srgb, var(--danger, var(--ds-danger)) 6%, transparent);
}
.btn-clear-all .material-symbols-outlined { font-size: 15px; }

/* List summary */
.list-summary { font-size: 12px; color: var(--text-light); margin-bottom: 8px; padding: 0 4px; }

.bug-list { display: flex; flex-direction: column; }
.bug-item {
  display: flex; align-items: flex-start; gap: 10px; padding: 12px;
  width: 100%; border: 0; border-bottom: 1px solid var(--border);
  background: transparent; color: inherit; font: inherit; text-align: left;
  cursor: pointer; transition: background 0.15s;
}
.bug-item:last-child { border-bottom: none; }
.bug-item:hover { background: var(--primary-bg); }
.bug-item.active { background: var(--primary-bg); }
.bug-item:focus-visible {
  outline: 2px solid var(--ds-primary);
  outline-offset: -2px;
}

.severity-dot { width: 10px; height: 10px; border-radius: 50%; margin-top: 5px; flex-shrink: 0; }
.severity-dot.critical { background: var(--danger); }
.severity-dot.high { background: var(--warning); }
.severity-dot.medium { background: var(--ds-ink-mute); }
.severity-dot.low { background: var(--ds-hairline); }

.bug-item.unread { border-left: 3px solid var(--primary); padding-left: 9px; }

.bug-item-info { display: block; flex: 1; min-width: 0; }
.bug-page-label { font-weight: 400; font-size: 12px; color: var(--ds-text-secondary); }
.bug-title { font-weight: 600; font-size: 14px; display: flex; align-items: center; gap: 6px; }

/* Unread dot — inline with title */
.unread-dot {
  display: inline-block; width: 8px; height: 8px; border-radius: 50%;
  background: var(--danger, var(--ds-danger)); flex-shrink: 0;
}

/* "新動態" tag in meta row */
.new-activity-tag {
  display: inline-block; padding: 1px 7px; border-radius: 10px;
  font-size: 10px; font-weight: 700;
  background: color-mix(in srgb, var(--danger, var(--ds-danger)) 12%, transparent);
  color: var(--danger, var(--ds-danger)); white-space: nowrap;
}

.bug-meta { display: flex; align-items: center; gap: 8px; margin-top: 4px; flex-wrap: wrap; }
.bug-date { font-size: 12px; color: var(--text-light); }
.bug-updated { display: inline-flex; align-items: center; gap: 2px; font-size: 12px; color: var(--text-light); }
.bug-updated .material-symbols-outlined { font-size: 14px; }
.bug-attach-hint {
  display: inline-flex; align-items: center; gap: 2px;
  font-size: 12px; color: var(--text-light);
}
.bug-attach-hint .material-symbols-outlined { font-size: 16px; }
.bug-comment-hint {
  display: inline-flex; align-items: center; gap: 2px;
  font-size: 12px; color: var(--text-light);
}
.bug-comment-hint .material-symbols-outlined { font-size: 16px; }

.status-tag {
  display: inline-block; padding: 2px 8px; border-radius: 12px;
  font-size: 11px; font-weight: 600;
}
.status-tag.new { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.status-tag.triaged { background: var(--ds-warning-wash); color: var(--ds-primary-text); }
.status-tag.in_progress { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.status-tag.resolved { background: var(--success-bg); color: var(--success); }
.status-tag.closed { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }
.status-tag.sm { font-size: 10px; padding: 1px 6px; }

.severity-tag { font-size: 13px; font-weight: 600; }
.severity-tag.critical { color: var(--danger); }
.severity-tag.high { color: var(--warning); }
.severity-tag.medium { color: var(--ds-ink-mute); }
.severity-tag.low { color: var(--ds-hairline); }

.loading-box { text-align: center; padding: 24px; color: var(--text-light); }
.empty-box { text-align: center; padding: 32px; color: var(--text-light); }
.empty-icon { font-size: 48px; opacity: 0.3; }

/* Pagination */
.pagination {
  display: flex; align-items: center; justify-content: center;
  gap: 4px; margin-top: 16px; padding-top: 12px;
  border-top: 1px solid var(--border);
}
.page-btn {
  display: flex; align-items: center; justify-content: center;
  min-width: 36px; height: 36px; padding: 0 8px;
  border: 1px solid var(--border); border-radius: 8px;
  background: var(--card-bg); color: var(--text);
  font-size: 13px; cursor: pointer; transition: all 0.15s;
}
.page-btn:hover:not(:disabled) { background: var(--primary-bg); border-color: var(--primary); }
.page-btn.active { background: var(--primary); color: var(--ds-canvas); border-color: var(--primary); }
.page-btn:disabled { opacity: 0.3; cursor: not-allowed; }
.page-btn .material-symbols-outlined { font-size: 20px; }
.page-ellipsis { padding: 0 4px; color: var(--text-light); font-size: 14px; }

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
.detail-header { display: flex; justify-content: space-between; align-items: flex-start; }
.detail-header h3 { margin: 0; font-size: 18px; }
.bugs-action-feedback {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin: 12px 0 0;
}
.btn-close-detail { background: none; border: none; cursor: pointer; color: var(--text-light); }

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

.detail-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin: 16px 0; font-size: 14px; }
.detail-description { margin: 12px 0; }
.detail-description strong { display: block; margin-bottom: 4px; }
.detail-description p { background: var(--ds-canvas); padding: 12px; border-radius: 8px; font-size: 14px; line-height: 1.6; white-space: pre-wrap; }
.triage-context-card {
  margin: 12px 0; padding: 10px 12px; border: 1px solid var(--border);
  border-radius: 8px; background: var(--ds-canvas-soft); font-size: 13px; line-height: 1.6;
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
.attachment-thumb-link {
  display: block; padding: 0; cursor: pointer; width: 120px; height: 120px; border-radius: 8px; overflow: hidden;
  border: 1px solid var(--border); background: var(--ds-canvas-soft);
}
.attachment-thumb { width: 100%; height: 100%; object-fit: cover; }

.admin-actions { margin: 16px 0; padding: 12px; background: var(--ds-warning-wash); border-radius: 8px; }
.action-row { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; flex-wrap: wrap; }
.action-row:last-child { margin-bottom: 0; }
.action-row label { font-size: 13px; font-weight: 600; min-width: 60px; }
.action-row select, .action-input { padding: 6px 10px; border: 1px solid var(--border); border-radius: 6px; font-size: 13px; }
.action-input { flex: 1; min-width: 120px; }
.action-input-evidence { min-width: 170px; }
.evidence-hint { color: var(--ds-text-secondary); font-size: 12px; line-height: 1.5; }

.btn-sm { padding: 6px 14px; border: none; border-radius: 6px; font-size: 13px; cursor: pointer; }
.btn-sm.btn-primary { background: var(--primary); color: var(--ds-canvas); }
.btn-sm.btn-primary:disabled { opacity: 0.4; cursor: not-allowed; }
.btn-sm.btn-ghost { background: var(--ds-canvas); border: 1px solid var(--border); color: var(--text); padding: 4px 10px; }
.btn-sm.btn-ghost:disabled { opacity: 0.4; cursor: not-allowed; }

.status-log-section { margin: 16px 0; }
.status-log-section strong { display: block; margin-bottom: 8px; }
.status-log-item { display: flex; align-items: center; gap: 8px; padding: 4px 0; font-size: 13px; }
.log-meta { color: var(--text-light); font-size: 12px; }
.log-note { color: var(--text); font-style: italic; }

.comments-section { margin-top: 16px; }
.comments-section strong { display: block; margin-bottom: 8px; }
.comment-item { padding: 10px 12px; background: var(--ds-canvas); border-radius: 8px; margin-bottom: 8px; }
.comment-item.internal { background: var(--ds-warning-wash); border-left: 3px solid var(--warning); }
.comment-header { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 4px; }
.comment-author { font-weight: 600; font-size: 13px; }
.comment-time { font-size: 12px; color: var(--text-light); }
.internal-tag { font-size: 10px; background: var(--warning); color: var(--ds-canvas); padding: 1px 6px; border-radius: 8px; }
.comment-body { font-size: 14px; line-height: 1.5; white-space: pre-wrap; }

.comment-form { margin-top: 12px; }
.form-textarea {
  width: 100%; padding: 10px; border: 1px solid var(--border);
  border-radius: 8px; font-size: 14px; font-family: inherit; resize: vertical;
}
.comment-form-actions { display: flex; justify-content: space-between; align-items: center; margin-top: 8px; }
.checkbox-label { font-size: 13px; cursor: pointer; display: flex; align-items: center; gap: 4px; }
</style>
