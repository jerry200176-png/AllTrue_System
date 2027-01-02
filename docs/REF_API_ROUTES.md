# REF — API Routes

> **GENERATED FILE — do not hand-edit.** Regenerate: `bash scripts/generate-ref-api-routes.sh`
> Source: `php artisan route:list --json` (api/* routes)
>
> Auth legend: `role`=role middleware group, `campus`=require_campus, `pin`=require_pin,
> `auth`=non-role authentication (for example API key), `public`=no enforcing auth middleware.
> ⚠️ `public` means no auth *middleware* — some public routes carry inline guards
> (X-Deploy-Secret, LINE channel signature, ParentSession bearer). Verify the route
> closure/controller before treating a `public` row as exposed (R60 checks belong in CI).

## /api/health

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/health` | `Closure` | public |

## /api/internal/opcache-reset

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/internal/opcache-reset` | `Closure` | public |

## /api/v1/accounting

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/accounting/bill-corrections` | `BillCorrectionLogController@index` | role |
| POST | `api/v1/accounting/bills/export` | `BillExportController@export` | role+campus |
| GET | `api/v1/accounting/contracts/{studentClass}/sessions` | `ContractSessionCoverageController@show` | role+campus |
| POST | `api/v1/accounting/courses/{id}/waive` | `AccountingController@waiveCourse` | role+campus |
| GET | `api/v1/accounting/ledger` | `AccountingController@ledger` | role+campus |
| GET | `api/v1/accounting/monthly-drafts` | `AccountingController@monthlyDrafts` | role+campus |
| GET | `api/v1/accounting/monthly-roster` | `MonthlyRosterController@index` | role+campus |
| GET | `api/v1/accounting/notes` | `BillingNoteController@index` | role+campus |
| POST | `api/v1/accounting/notes` | `BillingNoteController@store` | role+campus |
| GET | `api/v1/accounting/payments` | `AccountingController@payments` | role+campus |
| GET | `api/v1/accounting/payments/export` | `AccountingController@paymentsExport` | role+campus |
| GET | `api/v1/accounting/settled-courses` | `AccountingController@settledCourses` | role+campus |

## /api/v1/action-inbox

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/action-inbox` | `ActionInboxController@index` | role+campus |
| GET | `api/v1/action-inbox/cases/{id}` | `ActionInboxController@showCase` | role+campus |
| GET | `api/v1/action-inbox/count` | `ActionInboxController@count` | role+campus |

## /api/v1/admin

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/admin/ai-activity` | `AiActivityController@index` | role |
| GET | `api/v1/admin/assistant-model-usage` | `ScheduleSentenceController@usage` | role |
| GET | `api/v1/admin/billing-data-quality` | `BillingDataQualityController@index` | role |
| GET | `api/v1/admin/branch-health` | `BranchHealthController@index` | role |
| GET | `api/v1/admin/bug-reports` | `BugReportController@index` | role |
| GET | `api/v1/admin/business-digest` | `BusinessDigestController@index` | role |
| GET | `api/v1/admin/campuses` | `AdminCampusController@index` | role |
| POST | `api/v1/admin/campuses` | `AdminCampusController@store` | role |
| PUT | `api/v1/admin/campuses/{id}` | `AdminCampusController@update` | role |
| DELETE | `api/v1/admin/campuses/{id}` | `AdminCampusController@destroy` | role |
| GET | `api/v1/admin/campuses/{id}/reader-status` | `AdminCampusController@readerStatus` | role |
| GET | `api/v1/admin/data-checks` | `DataChecksController@index` | role+campus |
| GET | `api/v1/admin/duplicate-sessions/p2-review` | `AdminDuplicateSessionController@p2Review` | role+campus |
| PATCH | `api/v1/admin/duplicate-sessions/p2-review/{groupId}` | `AdminDuplicateSessionController@patchP2Review` | role+campus |
| POST | `api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve` | `AdminDuplicateSessionController@manualResolveP2Review` | role |
| POST | `api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve/undo` | `AdminDuplicateSessionController@undoManualResolveP2Review` | role |
| POST | `api/v1/admin/lessons/keep-one` | `ClassSessionHqCorrectionController@keepOne` | role |
| POST | `api/v1/admin/lessons/mark-not-held` | `ClassSessionController@markNotHeld` | role+campus |
| POST | `api/v1/admin/lessons/{id}/move-from-waived` | `ClassSessionHqCorrectionController@moveFromWaived` | role |
| POST | `api/v1/admin/lessons/{id}/move-from-waived/undo` | `ClassSessionHqCorrectionController@undoMoveFromWaived` | role |
| POST | `api/v1/admin/lessons/{id}/return-cancelled-debit` | `ClassSessionHqCorrectionController@returnCancelledDebit` | role |
| POST | `api/v1/admin/lessons/{id}/return-cancelled-debit/undo` | `ClassSessionHqCorrectionController@undoReturnCancelledDebit` | role |
| GET | `api/v1/admin/parent-message-weeks` | `ParentMessageWeeksController` | role |
| GET | `api/v1/admin/pop-inapp-agent-clients` | `PopInappApiClientController@index` | role |
| POST | `api/v1/admin/pop-inapp-agent-clients` | `PopInappApiClientController@store` | role |
| DELETE | `api/v1/admin/pop-inapp-agent-clients/{id}` | `PopInappApiClientController@destroy` | role |
| POST | `api/v1/admin/qa/parent-fixture` | `ParentPortalTestFixtureController@ensure` | role |
| POST | `api/v1/admin/qa/parent-fixture/session` | `ParentPortalTestFixtureController@session` | role |
| GET | `api/v1/admin/reconcile` | `AdminReconcileController@index` | role |
| GET | `api/v1/admin/reconcile/latest` | `AdminReconcileController@latest` | role |
| GET | `api/v1/admin/reconcile/latest/rows` | `AdminReconcileController@rows` | role |
| POST | `api/v1/admin/reset-data` | `ResetDataController` | role |
| GET | `api/v1/admin/routing-rules` | `AdminRoutingRuleController@index` | role |
| GET | `api/v1/admin/routing-rules/check` | `AdminRoutingRuleController@check` | role |
| POST | `api/v1/admin/routing-rules/versions` | `AdminRoutingRuleController@store` | role |
| POST | `api/v1/admin/routing-rules/versions/{version}/publish` | `AdminRoutingRuleController@publish` | role |
| GET | `api/v1/admin/student-classes/lookup` | `StudentClassLookupController@index` | role |
| GET | `api/v1/admin/teachers/duplicates` | `TeacherDuplicateController@index` | role |
| POST | `api/v1/admin/teachers/merge` | `TeacherDuplicateController@merge` | role |
| POST | `api/v1/admin/teachers/merge-preview` | `TeacherDuplicateController@preview` | role |
| POST | `api/v1/admin/triage-contract-links` | `TriageContractLinkController@store` | role |
| DELETE | `api/v1/admin/triage-contract-links/{id}` | `TriageContractLinkController@destroy` | role |
| GET | `api/v1/admin/triage-tokens` | `TriageTokenController@index` | role |
| POST | `api/v1/admin/triage-tokens` | `TriageTokenController@store` | role |
| DELETE | `api/v1/admin/triage-tokens/{id}` | `TriageTokenController@destroy` | role |

## /api/v1/admission-inquiries

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/admission-inquiries` | `AdmissionInquiryController@store` | public |
| GET | `api/v1/admission-inquiries` | `AdmissionInquiryController@index` | role+campus |
| GET | `api/v1/admission-inquiries/{admissionInquiry}` | `AdmissionInquiryController@show` | role+campus |
| POST | `api/v1/admission-inquiries/{admissionInquiry}/claim` | `AdmissionInquiryController@claim` | role+campus |
| POST | `api/v1/admission-inquiries/{admissionInquiry}/contact` | `AdmissionInquiryController@contact` | role+campus |
| POST | `api/v1/admission-inquiries/{admissionInquiry}/enroll` | `AdmissionInquiryController@linkEnrollment` | role+campus |
| POST | `api/v1/admission-inquiries/{admissionInquiry}/follow-up` | `AdmissionInquiryController@followUp` | role+campus |
| POST | `api/v1/admission-inquiries/{admissionInquiry}/lost` | `AdmissionInquiryController@markLost` | role+campus |
| POST | `api/v1/admission-inquiries/{admissionInquiry}/trial` | `AdmissionInquiryController@scheduleTrial` | role+campus |
| POST | `api/v1/admission-inquiries/{admissionInquiry}/trial-result` | `AdmissionInquiryController@recordResult` | role+campus |

## /api/v1/adoption

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/adoption/activity-log` | `AdoptionInsightsController@activityLog` | role+campus |
| GET | `api/v1/adoption/cross-branch-metrics` | `AdoptionInsightsController@crossBranchMetrics` | role |
| POST | `api/v1/adoption/events` | `AdoptionInsightsController@recordEvent` | role+campus |
| GET | `api/v1/adoption/task-tracker` | `AdoptionInsightsController@taskTracker` | role+campus |
| GET | `api/v1/adoption/weekly-metrics` | `AdoptionInsightsController@weeklyMetrics` | role+campus |

## /api/v1/alerts

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/alerts/tuition` | `AlertController@tuition` | role+campus |
| GET | `api/v1/alerts/tuition-slip/{studentClassId}` | `AlertController@tuitionSlipData` | role+campus |
| POST | `api/v1/alerts/tuition-slip/{studentClassId}/send-to-parents` | `AlertController@sendTuitionSlip` | role+campus |

## /api/v1/announcements

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/announcements` | `AnnouncementController@index` | role+campus |
| POST | `api/v1/announcements` | `AnnouncementController@store` | role+campus |
| GET | `api/v1/announcements/students` | `AnnouncementController@students` | role+campus |
| PUT | `api/v1/announcements/{announcement}` | `AnnouncementController@update` | role+campus |
| POST | `api/v1/announcements/{announcement}/activate` | `AnnouncementController@activate` | role+campus |
| POST | `api/v1/announcements/{announcement}/deactivate` | `AnnouncementController@deactivate` | role+campus |

## /api/v1/api-clients

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/api-clients` | `ApiClientController@index` | role+campus |
| POST | `api/v1/api-clients` | `ApiClientController@store` | role+campus |
| POST | `api/v1/api-clients/{apiClient}/revoke` | `ApiClientController@revoke` | role+campus |

## /api/v1/assistant-sentences

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/assistant-sentences` | `AssistantSentenceController@store` | role+campus |
| PATCH | `api/v1/assistant-sentences/{id}` | `AssistantSentenceController@update` | role+campus |

## /api/v1/attendance

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/attendance` | `AttendanceController@index` | role+campus |
| POST | `api/v1/attendance` | `AttendanceController@store` | role+campus |
| POST | `api/v1/attendance/batch-mark` | `AttendanceController@batchMark` | role+campus |
| GET | `api/v1/attendance/ended-sessions` | `AttendanceController@endedSessions` | role+campus |
| POST | `api/v1/attendance/swipe` | `AttendanceController@swipe` | auth |
| PATCH | `api/v1/attendance/{id}` | `AttendanceController@update` | role+campus |
| DELETE | `api/v1/attendance/{id}` | `AttendanceController@destroy` | role+campus |
| POST | `api/v1/attendance/{id}/convert-to-attended` | `AttendanceController@convertToAttended` | role+campus |

## /api/v1/auth

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/auth/forgot-password` | `PasswordResetRequestController@store` | public |
| POST | `api/v1/auth/login` | `AuthController@login` | public |
| POST | `api/v1/auth/login/choose` | `AuthController@chooseAccount` | public |
| POST | `api/v1/auth/register` | `AuthController@register` | public |

## /api/v1/backfill

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/backfill/register-subject-units` | `BackfillController@registerSubjectUnits` | role+campus |

## /api/v1/bank-reconciliation

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/bank-reconciliation` | `BankReconciliationController@index` | role+campus |
| POST | `api/v1/bank-reconciliation/import` | `BankReconciliationController@importCsv` | role+campus |
| POST | `api/v1/bank-reconciliation/{id}/reconcile` | `BankReconciliationController@reconcile` | role+campus |
| GET | `api/v1/bank-reconciliation/{id}/suggest` | `BankReconciliationController@suggestMatches` | role+campus |

## /api/v1/binding-requests

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/binding-requests` | `BindingRequestController@index` | role+campus |
| GET | `api/v1/binding-requests/pending-count` | `BindingRequestController@pendingCount` | role+campus |
| POST | `api/v1/binding-requests/review` | `BindingRequestController@review` | role+campus |
| POST | `api/v1/binding-requests/students` | `BindingRequestController@students` | role+campus |

## /api/v1/bindings

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/bindings` | `BindingController@index` | role+campus |
| POST | `api/v1/bindings` | `BindingController@store` | role+campus |
| GET | `api/v1/bindings/conflicts` | `BindingConflictController@index` | role+campus |
| POST | `api/v1/bindings/conflicts/{id}/resolve` | `BindingConflictController@resolve` | role+campus |
| GET | `api/v1/bindings/metrics` | `BindingController@metrics` | role+campus |
| GET | `api/v1/bindings/stats` | `BindingController@stats` | role+campus |
| GET | `api/v1/bindings/{id}` | `BindingController@show` | role+campus |
| DELETE | `api/v1/bindings/{id}` | `BindingController@destroy` | role+campus |

## /api/v1/branches

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/branches` | `CampusController@listPublic` | public |

## /api/v1/bug-reports

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/bug-reports/{bugReport}/attachments/{attachment}` | `BugReportController@showAttachment` | public |

## /api/v1/bugs

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/bugs` | `BugReportController@store` | role+campus |
| GET | `api/v1/bugs` | `BugReportController@index` | role+campus |
| POST | `api/v1/bugs/mark-inbox-seen` | `BugReportController@markInboxSeen` | role+campus |
| GET | `api/v1/bugs/open-on-page` | `BugReportController@openOnPage` | role+campus |
| GET | `api/v1/bugs/unread-badge` | `BugReportController@unreadBadge` | role+campus |
| GET | `api/v1/bugs/{id}` | `BugReportController@show` | role+campus |
| POST | `api/v1/bugs/{id}/comments` | `BugReportController@addComment` | role+campus |
| PATCH | `api/v1/bugs/{id}/comments/{commentId}/visibility` | `BugReportController@updateCommentVisibility` | role+campus |
| POST | `api/v1/bugs/{id}/reporter-verify` | `BugReportController@reporterVerify` | role+campus |
| POST | `api/v1/bugs/{id}/status` | `BugReportController@updateStatus` | role+campus |

## /api/v1/calendar

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/calendar/teacher-colors` | `TeacherColorController@index` | role |
| PUT | `api/v1/calendar/teacher-colors/{teacherId}` | `TeacherColorController@update` | role |

## /api/v1/campuses

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/campuses` | `CampusController@index` | role+campus |

## /api/v1/chat

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| DELETE | `api/v1/chat/messages/{messageId}` | `ChatController@deleteMessage` | role+campus |
| GET | `api/v1/chat/threads` | `ChatController@threads` | role+campus |
| POST | `api/v1/chat/threads/dm` | `ChatController@createDm` | role+campus |
| POST | `api/v1/chat/threads/group` | `ChatController@createGroup` | role+campus |
| DELETE | `api/v1/chat/threads/{threadId}` | `ChatController@deleteThread` | role+campus |
| PATCH | `api/v1/chat/threads/{threadId}` | `ChatController@updateThread` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/attachments` | `ChatController@uploadAttachment` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/leave` | `ChatController@leaveThread` | role+campus |
| GET | `api/v1/chat/threads/{threadId}/members` | `ChatController@getMembers` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/members` | `ChatController@addMembers` | role+campus |
| DELETE | `api/v1/chat/threads/{threadId}/members/{userId}` | `ChatController@removeMember` | role+campus |
| GET | `api/v1/chat/threads/{threadId}/messages` | `ChatController@messages` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/messages` | `ChatController@sendMessage` | role+campus |
| GET | `api/v1/chat/threads/{threadId}/messages/{messageId}/attachment` | `ChatController@showAttachment` | public |
| GET | `api/v1/chat/threads/{threadId}/messages/{messageId}/attachment-url` | `ChatController@attachmentUrl` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/pin` | `ChatController@pinThread` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/read` | `ChatController@markRead` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/transfer-owner` | `ChatController@transferOwner` | role+campus |
| POST | `api/v1/chat/threads/{threadId}/typing` | `ChatController@typing` | role+campus |
| GET | `api/v1/chat/unread-count` | `ChatController@unreadCount` | role+campus |

## /api/v1/class-sessions

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/class-sessions` | `ClassSessionController@index` | role+campus |
| POST | `api/v1/class-sessions/batch` | `ClassSessionController@batchStore` | role+campus |
| POST | `api/v1/class-sessions/ensure-projected` | `ClassSessionController@ensureProjected` | role+campus |
| GET | `api/v1/class-sessions/projection` | `ClassSessionController@projection` | role+campus |
| PATCH | `api/v1/class-sessions/{id}` | `ClassSessionController@update` | role+campus |
| POST | `api/v1/class-sessions/{id}/reassign-contract` | `ClassSessionController@reassignContract` | role+campus |
| GET | `api/v1/class-sessions/{id}/reassign-contract-targets` | `ClassSessionController@reassignContractTargets` | role+campus |
| GET | `api/v1/class-sessions/{id}/recovery` | `ClassSessionController@recovery` | role+campus |
| POST | `api/v1/class-sessions/{id}/restore` | `ClassSessionController@restore` | role+campus |
| POST | `api/v1/class-sessions/{id}/substitute` | `ClassSessionController@substitute` | role+campus |
| POST | `api/v1/class-sessions/{id}/substitute/undo` | `SubstituteController@undo` | role+campus |

## /api/v1/course-contract-groups

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/course-contract-groups` | `CourseContractGroupController@index` | role+campus |
| POST | `api/v1/course-contract-groups` | `CourseContractGroupController@store` | role+campus |
| POST | `api/v1/course-contract-groups/{id}/members` | `CourseContractGroupController@addMember` | role+campus |
| DELETE | `api/v1/course-contract-groups/{id}/members/{memberId}` | `CourseContractGroupController@unlinkMember` | role+campus |

## /api/v1/course-packages

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/course-packages` | `CoursePackageController@index` | role+campus |
| POST | `api/v1/course-packages/create-multi-subject` | `CoursePackageController@createMultiSubject` | role+campus |
| GET | `api/v1/course-packages/{id}` | `CoursePackageController@show` | role+campus |
| PUT | `api/v1/course-packages/{id}` | `CoursePackageController@update` | role+campus |
| POST | `api/v1/course-packages/{id}/bind-courses` | `CoursePackageController@bindCourses` | role+campus |
| POST | `api/v1/course-packages/{id}/close` | `CoursePackageCloseController@close` | role+campus |
| POST | `api/v1/course-packages/{id}/close/undo` | `CoursePackageCloseController@undo` | role+campus |
| POST | `api/v1/course-packages/{id}/manual-sessions/batch` | `PackageSessionBatchController@store` | role+campus |
| POST | `api/v1/course-packages/{id}/manual-sessions/batch-check` | `PackageSessionBatchController@check` | role+campus |
| POST | `api/v1/course-packages/{id}/month-bill` | `CoursePackageController@monthBill` | role+campus |
| POST | `api/v1/course-packages/{id}/rebalance` | `CoursePackageController@rebalance` | role+campus |
| POST | `api/v1/course-packages/{id}/rebuild-ledger` | `CoursePackageController@rebuildLedger` | role+campus |
| POST | `api/v1/course-packages/{id}/recompute` | `CoursePackageController@recompute` | role+campus |

## /api/v1/curriculum-templates

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/curriculum-templates` | `CurriculumTemplateController@index` | role+campus |
| POST | `api/v1/curriculum-templates` | `CurriculumTemplateController@store` | role+campus |
| POST | `api/v1/curriculum-templates/outline` | `CurriculumTemplateController@storeOutline` | role+campus |
| GET | `api/v1/curriculum-templates/{template}` | `CurriculumTemplateController@show` | role+campus |
| PATCH | `api/v1/curriculum-templates/{template}` | `CurriculumTemplateController@update` | role+campus |
| POST | `api/v1/curriculum-templates/{template}/archive` | `CurriculumTemplateController@archive` | role+campus |
| PATCH | `api/v1/curriculum-templates/{template}/outline` | `CurriculumTemplateController@updateOutline` | role+campus |
| PUT | `api/v1/curriculum-templates/{template}/units` | `CurriculumTemplateController@replaceUnits` | role+campus |

## /api/v1/director

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/director/operations-trust` | `DirectorOperationsTrustController@show` | role+campus |
| GET | `api/v1/director/today-sessions` | `DirectorTodaySessionsController` | role+campus |

## /api/v1/directors

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/directors` | `DirectorAccountController@index` | role+campus |
| GET | `api/v1/directors/pending` | `DirectorAccountController@pending` | role+campus |
| POST | `api/v1/directors/register` | `DirectorAccountController@register` | public |
| DELETE | `api/v1/directors/{id}` | `DirectorAccountController@destroy` | role+campus |
| POST | `api/v1/directors/{id}/approve` | `DirectorAccountController@approve` | role+campus |
| PUT | `api/v1/directors/{id}/campuses` | `DirectorAccountController@updateCampuses` | role+campus |
| POST | `api/v1/directors/{id}/reject` | `DirectorAccountController@reject` | role+campus |
| POST | `api/v1/directors/{id}/reset-password` | `DirectorAccountController@resetPassword` | role+campus |

## /api/v1/dunning

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/dunning/history` | `DunningController@history` | role+campus |
| GET | `api/v1/dunning/rules` | `DunningController@rules` | role+campus |
| POST | `api/v1/dunning/trigger` | `DunningController@trigger` | role+campus |

## /api/v1/enrollments

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/enrollments` | `EnrollmentController@store` | role+campus |

## /api/v1/exam-periods

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/exam-periods` | `SchoolExamPeriodController@index` | role+campus |
| POST | `api/v1/exam-periods` | `SchoolExamPeriodController@store` | role+campus |
| GET | `api/v1/exam-periods/schools` | `SchoolExamPeriodController@schools` | role+campus |
| PATCH | `api/v1/exam-periods/{period}` | `SchoolExamPeriodController@update` | role+campus |
| DELETE | `api/v1/exam-periods/{period}` | `SchoolExamPeriodController@destroy` | role+campus |

## /api/v1/exam-rounds

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/exam-rounds` | `ExamRoundController@index` | role+campus |
| POST | `api/v1/exam-rounds` | `ExamRoundController@store` | role+campus |
| GET | `api/v1/exam-rounds/{examRound}` | `ExamRoundController@show` | role+campus |
| PATCH | `api/v1/exam-rounds/{examRound}` | `ExamRoundController@update` | role+campus |
| DELETE | `api/v1/exam-rounds/{examRound}` | `ExamRoundController@destroy` | role+campus |
| POST | `api/v1/exam-rounds/{examRound}/close` | `ExamRoundController@close` | role+campus |
| GET | `api/v1/exam-rounds/{examRound}/history` | `ExamRoundController@history` | role+campus |
| GET | `api/v1/exam-rounds/{examRound}/progress` | `ExamRoundController@progress` | role+campus |
| POST | `api/v1/exam-rounds/{examRound}/publish` | `ExamRoundController@publish` | role+campus |
| POST | `api/v1/exam-rounds/{examRound}/restore` | `ExamRoundController@restore` | role+campus |
| POST | `api/v1/exam-rounds/{examRound}/scores` | `ExamRoundController@upsertScores` | role+campus |
| GET | `api/v1/exam-rounds/{examRound}/students` | `ExamRoundController@students` | role+campus |

## /api/v1/exception-workflows

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/exception-workflows` | `ExceptionWorkflowController@index` | role+campus |
| GET | `api/v1/exception-workflows/{id}` | `ExceptionWorkflowController@show` | role+campus |
| POST | `api/v1/exception-workflows/{id}/confirm-candidate` | `ExceptionWorkflowController@confirmCandidate` | role+campus |
| POST | `api/v1/exception-workflows/{id}/generate-candidates` | `ExceptionWorkflowController@generateCandidates` | role+campus |
| POST | `api/v1/exception-workflows/{id}/reject` | `ExceptionWorkflowController@reject` | role+campus |
| POST | `api/v1/exception-workflows/{id}/waive` | `ExceptionWorkflowController@waive` | role+campus |

## /api/v1/fee-charges

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/fee-charges` | `FeeLedgerController@storeCharges` | role+campus |
| POST | `api/v1/fee-charges/{id}/pay` | `FeeLedgerController@pay` | role+campus |
| POST | `api/v1/fee-charges/{id}/void` | `FeeLedgerController@voidCharge` | role+campus |

## /api/v1/fee-ledger

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/fee-ledger` | `FeeLedgerController@index` | role+campus |

## /api/v1/fee-payouts

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/fee-payouts` | `FeeLedgerController@storePayout` | role+campus |
| POST | `api/v1/fee-payouts/{id}/void` | `FeeLedgerController@voidPayout` | role+campus |

## /api/v1/finance

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/finance/ar-aging` | `FinanceController@arAging` | role+campus |
| GET | `api/v1/finance/consolidated-summary` | `FinanceController@consolidatedSummary` | role+campus |
| GET | `api/v1/finance/duplicate-courses` | `FinanceController@duplicateCourses` | role+campus |
| GET | `api/v1/finance/gl-export` | `FinanceController@glExport` | role+campus |
| GET | `api/v1/finance/outstanding` | `FinanceController@outstanding` | role+campus |
| GET | `api/v1/finance/parttime-payroll` | `FinanceController@parttimePayroll` | role+campus+pin |
| PUT | `api/v1/finance/parttime-payroll/admin-bonus` | `ParttimePayrollAdminBonusController@upsert` | role+campus+pin |
| DELETE | `api/v1/finance/parttime-payroll/admin-bonus` | `ParttimePayrollAdminBonusController@destroy` | role+campus+pin |
| GET | `api/v1/finance/parttime-payroll/export` | `FinanceController@parttimePayrollExport` | role+campus+pin |
| POST | `api/v1/finance/parttime-payroll/lock` | `FinanceController@parttimePayrollLock` | role+campus+pin |
| POST | `api/v1/finance/parttime-payroll/reopen` | `FinanceController@parttimePayrollReopen` | role+campus+pin |
| GET | `api/v1/finance/parttime-payroll/rules` | `FinanceController@parttimePayrollRules` | role+campus+pin |
| PUT | `api/v1/finance/parttime-payroll/rules` | `FinanceController@parttimePayrollRulesUpdate` | role+campus+pin |
| GET | `api/v1/finance/parttime-payroll/teacher-rules` | `FinanceController@parttimePayrollTeacherRules` | role+campus+pin |
| PUT | `api/v1/finance/parttime-payroll/teacher-rules` | `FinanceController@parttimePayrollTeacherRulesUpdate` | role+campus+pin |
| DELETE | `api/v1/finance/parttime-payroll/teacher-rules` | `FinanceController@parttimePayrollTeacherRulesDelete` | role+campus+pin |
| GET | `api/v1/finance/parttime-payroll/{teacherId}/sessions` | `FinanceController@parttimePayrollSessions` | role+campus+pin |
| GET | `api/v1/finance/periods` | `AccountingPeriodController@index` | role+campus |
| POST | `api/v1/finance/periods/close` | `AccountingPeriodController@close` | role+campus |
| POST | `api/v1/finance/periods/reopen` | `AccountingPeriodController@reopen` | role+campus |
| GET | `api/v1/finance/revenue` | `FinanceController@revenue` | role+campus |
| GET | `api/v1/finance/subject-units` | `FinanceController@subjectUnits` | role+campus |
| GET | `api/v1/finance/subject-units/timeline` | `FinanceController@subjectUnitsTimeline` | role+campus |
| GET | `api/v1/finance/summary` | `FinanceController@summary` | role+campus |
| GET | `api/v1/finance/teacher-eligibility` | `TeacherEligibilityController@index` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/achievements` | `TeacherEligibilityInputController@storeAchievement` | role+campus+pin |
| PUT | `api/v1/finance/teacher-eligibility/achievements/{id}` | `TeacherEligibilityInputController@updateAchievement` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/achievements/{id}/verify` | `TeacherEligibilityInputController@verifyAchievement` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/achievements/{id}/withdraw` | `TeacherEligibilityInputController@withdrawAchievement` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/admin-allowances` | `TeacherEligibilityInputController@storeAdminAllowance` | role+campus+pin |
| PUT | `api/v1/finance/teacher-eligibility/admin-allowances/{id}` | `TeacherEligibilityInputController@updateAdminAllowance` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/admin-allowances/{id}/approve` | `TeacherEligibilityInputController@approveAdminAllowance` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/admin-allowances/{id}/confirm` | `TeacherEligibilityInputController@confirmAdminAllowance` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/admin-allowances/{id}/withdraw` | `TeacherEligibilityInputController@withdrawAdminAllowance` | role+campus+pin |
| GET | `api/v1/finance/teacher-eligibility/campus-hours` | `TeacherEligibilityController@campusHours` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/cash-adjustments` | `TeacherEligibilityInputController@storeCashAdjustment` | role+campus+pin |
| PUT | `api/v1/finance/teacher-eligibility/cash-adjustments/{id}` | `TeacherEligibilityInputController@updateCashAdjustment` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/cash-adjustments/{id}/approve` | `TeacherEligibilityInputController@approveCashAdjustment` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/cash-adjustments/{id}/confirm` | `TeacherEligibilityInputController@confirmCashAdjustment` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/cash-adjustments/{id}/withdraw` | `TeacherEligibilityInputController@withdrawCashAdjustment` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/deductions` | `TeacherEligibilityInputController@storeDeduction` | role+campus+pin |
| PUT | `api/v1/finance/teacher-eligibility/deductions/{id}` | `TeacherEligibilityInputController@updateDeduction` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/deductions/{id}/approve` | `TeacherEligibilityInputController@approveDeduction` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/deductions/{id}/confirm` | `TeacherEligibilityInputController@confirmDeduction` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/deductions/{id}/withdraw` | `TeacherEligibilityInputController@withdrawDeduction` | role+campus+pin |
| GET | `api/v1/finance/teacher-eligibility/export` | `TeacherEligibilityController@export` | role+campus+pin |
| GET | `api/v1/finance/teacher-eligibility/inputs` | `TeacherEligibilityInputController@index` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/lock` | `TeacherEligibilityController@lock` | role+campus+pin |
| POST | `api/v1/finance/teacher-eligibility/reopen` | `TeacherEligibilityController@reopen` | role+campus+pin |
| GET | `api/v1/finance/teacher-payroll` | `FinanceController@teacherPayroll` | role+campus+pin |

## /api/v1/github

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/github/issues` | `GitHubIssueController@index` | role |

## /api/v1/global-search

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/global-search` | `GlobalSearchController@index` | role+campus |

## /api/v1/grade-promotions

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/grade-promotions/confirm` | `GradePromotionController@confirm` | role+campus |
| GET | `api/v1/grade-promotions/preview` | `GradePromotionController@preview` | role+campus |

## /api/v1/health

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/health` | `Closure` | public |
| GET | `api/v1/health/detailed` | `Closure` | public |

## /api/v1/invoices

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/invoices` | `BillingController@index` | role+campus |
| POST | `api/v1/invoices` | `BillingController@store` | role+campus |
| GET | `api/v1/invoices/export` | `ExportController@invoices` | role+campus |
| POST | `api/v1/invoices/{invoice}/correction/apply` | `BillCorrectionController@apply` | role+campus |
| POST | `api/v1/invoices/{invoice}/correction/preview` | `BillCorrectionController@preview` | role+campus |
| POST | `api/v1/invoices/{invoice}/exception-void` | `BillingController@exceptionVoidInvoice` | role+campus |
| POST | `api/v1/invoices/{invoice}/payments` | `BillingController@recordPayment` | role+campus |
| POST | `api/v1/invoices/{invoice}/send-to-parents` | `BillingController@sendToParents` | role+campus |
| GET | `api/v1/invoices/{invoice}/slip-data` | `BillingController@slipData` | role+campus |
| POST | `api/v1/invoices/{invoice}/void` | `BillingController@voidInvoice` | role+campus |

## /api/v1/learning-plan-units

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/learning-plan-units/candidates` | `StudentPlanUnitLessonController@candidates` | role+campus |

## /api/v1/learning-plans

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| PATCH | `api/v1/learning-plans/{plan}` | `StudentLearningPlanController@update` | role+campus |
| POST | `api/v1/learning-plans/{plan}/recalculate` | `StudentLearningPlanController@recalculate` | role+campus |
| PATCH | `api/v1/learning-plans/{plan}/units/{unit}` | `StudentLearningPlanController@updateUnit` | role+campus |

## /api/v1/learning-record-feedbacks

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/learning-record-feedbacks` | `LearningRecordFeedbackController@index` | role+campus |
| GET | `api/v1/learning-record-feedbacks/analytics` | `LearningRecordFeedbackController@analytics` | role+campus |
| POST | `api/v1/learning-record-feedbacks/{feedback}/dismiss-awaiting` | `LearningRecordFeedbackController@dismissAwaiting` | role+campus |
| POST | `api/v1/learning-record-feedbacks/{feedback}/read` | `LearningRecordFeedbackController@markRead` | role+campus |
| GET | `api/v1/learning-record-feedbacks/{feedback}/replies` | `LearningRecordFeedbackController@replies` | role+campus |
| POST | `api/v1/learning-record-feedbacks/{feedback}/reply` | `LearningRecordFeedbackController@staffReply` | role+campus |

## /api/v1/learning-record-teacher-comments

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/learning-record-teacher-comments/{comment}/read` | `LearningRecordTeacherCommentController@markRead` | role+campus |

## /api/v1/learning-records

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/learning-records` | `LearningRecordController@index` | role+campus |
| POST | `api/v1/learning-records` | `LearningRecordController@store` | role+campus |
| POST | `api/v1/learning-records/backdoor-approve` | `LearningRecordController@backdoorApprove` | role+campus |
| POST | `api/v1/learning-records/batch-approve` | `LearningRecordController@batchApprove` | role+campus |
| POST | `api/v1/learning-records/batch-reject` | `LearningRecordController@batchReject` | role+campus |
| POST | `api/v1/learning-records/batch-request-changes` | `LearningRecordController@batchRequestChanges` | role+campus |
| POST | `api/v1/learning-records/bulk-backdoor-approve` | `LearningRecordController@bulkBackdoorApprove` | role+campus |
| POST | `api/v1/learning-records/ensure-past` | `LearningRecordController@ensurePastRecords` | role+campus |
| GET | `api/v1/learning-records/latest-approved-summary` | `LearningRecordController@latestApprovedSummary` | role+campus |
| POST | `api/v1/learning-records/reschedule-session` | `LearningRecordController@rescheduleSession` | role+campus |
| POST | `api/v1/learning-records/{learningRecord}` | `LearningRecordController@update` | role+campus |
| PUT | `api/v1/learning-records/{learningRecord}` | `LearningRecordController@update` | role+campus |
| DELETE | `api/v1/learning-records/{learningRecord}` | `LearningRecordController@destroy` | role+campus |
| POST | `api/v1/learning-records/{learningRecord}/approve` | `LearningRecordController@approve` | role+campus |
| GET | `api/v1/learning-records/{learningRecord}/author-snapshots` | `LearningRecordAuthorSnapshotController@index` | role+campus |
| PUT | `api/v1/learning-records/{learningRecord}/plan-units` | `StudentPlanUnitLessonController@sync` | role+campus |
| POST | `api/v1/learning-records/{learningRecord}/reject` | `LearningRecordController@reject` | role+campus |
| POST | `api/v1/learning-records/{learningRecord}/request-changes` | `LearningRecordController@requestChanges` | role+campus |
| POST | `api/v1/learning-records/{learningRecord}/rollback-approval` | `LearningRecordController@rollbackApproval` | role+campus |
| PATCH | `api/v1/learning-records/{learningRecord}/teacher` | `LearningRecordController@updateTeacher` | role+campus |
| PUT | `api/v1/learning-records/{learningRecord}/teacher-comment` | `LearningRecordTeacherCommentController@upsert` | role+campus |

## /api/v1/leave-cases

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/leave-cases/pending` | `LeaveTeacherStageController@teacherIndex` | role+campus |
| GET | `api/v1/leave-cases/{id}/suggested-slots` | `LeaveTeacherStageController@teacherSuggestedSlots` | role+campus |
| POST | `api/v1/leave-cases/{id}/teacher-confirm` | `LeaveTeacherStageController@teacherConfirm` | role+campus |

## /api/v1/line

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/line/notify-settings` | `LineWebhookController@notifySettings` | role+campus |
| PUT | `api/v1/line/notify-settings` | `LineWebhookController@saveNotifySettings` | role+campus |
| POST | `api/v1/line/settings` | `LineWebhookController@saveSettings` | role+campus |
| GET | `api/v1/line/status` | `LineWebhookController@status` | role+campus |
| POST | `api/v1/line/webhook` | `LineWebhookController@handleDomainBased` | public |
| POST | `api/v1/line/webhook/{campusId}` | `LineWebhookController@handle` | public |

## /api/v1/me

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/me` | `AuthController@me` | public |
| PUT | `api/v1/me` | `AuthController@updateMe` | public |
| POST | `api/v1/me/avatar` | `AuthController@uploadAvatar` | public |
| GET | `api/v1/me/awaiting-reply-count` | `LearningRecordFeedbackController@awaitingReplyCount` | role+campus |
| GET | `api/v1/me/exam-pending-summary` | `ExamRoundController@pendingSummary` | role+campus |
| GET | `api/v1/me/learning-pending-summary` | `LearningRecordController@teacherPendingBadgeSummary` | role+campus |
| GET | `api/v1/me/learning-progress-summary` | `LearningRecordController@teacherLearningProgressSummary` | role+campus |
| GET | `api/v1/me/month-pay` | `FinanceController@myMonthPay` | role+campus+pin |
| GET | `api/v1/me/notification-preferences` | `AuthController@notificationPreferences` | public |
| PUT | `api/v1/me/notification-preferences` | `AuthController@updateNotificationPreferences` | public |
| POST | `api/v1/me/pin/lock` | `PinVerificationController@lock` | public |
| POST | `api/v1/me/pin/reset` | `PinVerificationController@reset` | public |
| POST | `api/v1/me/pin/set` | `PinVerificationController@set` | public |
| GET | `api/v1/me/pin/status` | `PinVerificationController@status` | public |
| POST | `api/v1/me/pin/verify` | `PinVerificationController@verify` | public |
| GET | `api/v1/me/security` | `AuthController@security` | public |
| POST | `api/v1/me/security/logout-others` | `AuthController@logoutOtherSessions` | public |
| DELETE | `api/v1/me/security/sessions/{id}` | `AuthController@revokeSession` | public |
| GET | `api/v1/me/teacher-link` | `DirectorTeacherLinkController@show` | role |
| POST | `api/v1/me/teacher-link` | `DirectorTeacherLinkController@store` | role |
| DELETE | `api/v1/me/teacher-link` | `DirectorTeacherLinkController@destroy` | role |
| GET | `api/v1/me/today-attendance` | `TeacherTodaySessionsController` | role+campus |
| GET | `api/v1/me/unread-feedback-count` | `LearningRecordFeedbackController@unreadCount` | role+campus |
| GET | `api/v1/me/week-hours` | `FinanceController@myWeekHours` | role+campus |

## /api/v1/notifications

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/notifications` | `NotificationController@index` | role+campus |
| POST | `api/v1/notifications/read-all` | `NotificationController@markAllRead` | role+campus |
| POST | `api/v1/notifications/sync` | `NotificationController@sync` | role+campus |
| GET | `api/v1/notifications/unread-count` | `NotificationController@unreadCount` | role+campus |
| POST | `api/v1/notifications/{notificationId}/read` | `NotificationController@markRead` | role+campus |
| POST | `api/v1/notifications/{notificationId}/tuition-paid` | `NotificationController@markTuitionPaid` | role+campus |

## /api/v1/parent-feedback

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/parent-feedback` | `ParentFeedbackController@index` | role+campus |
| GET | `api/v1/parent-feedback/for-teacher` | `ParentFeedbackController@forTeacher` | role+campus |
| GET | `api/v1/parent-feedback/unread-count` | `ParentFeedbackController@unreadCount` | role+campus |
| POST | `api/v1/parent-feedback/{id}/mark-read` | `ParentFeedbackController@markRead` | role+campus |
| POST | `api/v1/parent-feedback/{id}/read` | `ParentFeedbackController@markReadByTeacher` | role+campus |
| GET | `api/v1/parent-feedback/{id}/replies` | `ParentFeedbackController@replies` | role+campus |
| POST | `api/v1/parent-feedback/{id}/reply` | `ParentFeedbackController@reply` | role+campus |

## /api/v1/parent-messages

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/parent-messages` | `ParentMessageController@index` | role+campus |
| POST | `api/v1/parent-messages/{id}/close` | `ParentMessageController@close` | role+campus |
| POST | `api/v1/parent-messages/{id}/reply` | `ParentMessageController@reply` | role+campus |

## /api/v1/parent

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/parent/billing-history` | `ParentPortalController@billingHistory` | public |
| GET | `api/v1/parent/binding-form` | `BindingRequestController@form` | public |
| GET | `api/v1/parent/dashboard` | `ParentPortalController@dashboard` | public |
| POST | `api/v1/parent/events` | `ParentPortalController@recordParentEvent` | public |
| GET | `api/v1/parent/exam-reportable` | `ParentExamResultController@reportable` | public |
| GET | `api/v1/parent/exam-results` | `ParentExamResultController@index` | public |
| POST | `api/v1/parent/exam-rounds/{examRound}/self-report` | `ParentExamResultController@report` | public |
| POST | `api/v1/parent/feedback` | `ParentFeedbackController@store` | public |
| GET | `api/v1/parent/learning-records/{learningRecord}/feedback` | `LearningRecordFeedbackController@parentShow` | public |
| PUT | `api/v1/parent/learning-records/{learningRecord}/feedback` | `LearningRecordFeedbackController@parentUpsert` | public |
| POST | `api/v1/parent/learning-records/{learningRecord}/feedback/reply` | `LearningRecordFeedbackController@parentReply` | public |
| POST | `api/v1/parent/leave-cases/{id}/pick` | `LeaveTeacherStageController@parentPick` | public |
| GET | `api/v1/parent/leave-cases/{id}/slots` | `LeaveTeacherStageController@parentSlots` | public |
| POST | `api/v1/parent/login` | `ParentPortalController@login` | public |
| POST | `api/v1/parent/login-line` | `ParentPortalController@loginWithLine` | public |
| GET | `api/v1/parent/notification-preferences` | `ParentPortalController@getNotificationPreferences` | public |
| PUT | `api/v1/parent/notification-preferences` | `ParentPortalController@setNotificationPreferences` | public |
| GET | `api/v1/parent/payment-message/{studentId}` | `ParentPortalController@paymentMessage` | role+campus |
| POST | `api/v1/parent/payment-message/{studentId}/send` | `ParentPortalController@sendPaymentMessage` | role+campus |
| GET | `api/v1/parent/resolve-liff` | `ParentPortalController@resolveLiff` | public |
| POST | `api/v1/parent/sessions/{sessionId}/leave` | `ParentPortalController@requestLeave` | public |
| GET | `api/v1/parent/study-tasks` | `ParentStudyTaskController@week` | public |
| POST | `api/v1/parent/switch-student` | `ParentPortalController@switchStudent` | public |
| GET | `api/v1/parent/system-trust-summary` | `SystemTrustController@parentSummary` | public |
| POST | `api/v1/parent/telegram-bind-code` | `TelegramBindCodeController@issue` | public |

## /api/v1/part-time-rate-cards

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/part-time-rate-cards` | `PartTimeRateCardController@index` | role+campus+pin |
| POST | `api/v1/part-time-rate-cards` | `PartTimeRateCardController@store` | role+campus+pin |
| PUT | `api/v1/part-time-rate-cards/{id}` | `PartTimeRateCardController@update` | role+campus+pin |
| DELETE | `api/v1/part-time-rate-cards/{id}` | `PartTimeRateCardController@destroy` | role+campus+pin |

## /api/v1/payment-reports

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/payment-reports` | `PaymentReportController@index` | role+campus |
| POST | `api/v1/payment-reports/confirm-batch` | `PaymentReportController@confirmBatch` | role+campus |
| POST | `api/v1/payment-reports/director-record` | `PaymentReportController@directorRecord` | role+campus |
| POST | `api/v1/payment-reports/director-record-batch` | `PaymentReportController@directorRecordBatch` | role+campus |
| POST | `api/v1/payment-reports/legacy-flag-clear` | `PaymentReportController@clearLegacyFlag` | role+campus |
| PUT | `api/v1/payment-reports/{id}/confirm` | `PaymentReportController@confirm` | role+campus |
| POST | `api/v1/payment-reports/{id}/reassign` | `ReceiptReassignController@reassign` | role+campus |
| GET | `api/v1/payment-reports/{id}/reassign-targets` | `ReceiptReassignController@targets` | role+campus |
| GET | `api/v1/payment-reports/{id}/receipt` | `PaymentReportController@receipt` | role+campus |
| POST | `api/v1/payment-reports/{id}/receipt/send-to-parents` | `PaymentReportController@sendReceiptToParents` | role+campus |
| PUT | `api/v1/payment-reports/{id}/reject` | `PaymentReportController@reject` | role+campus |
| PUT | `api/v1/payment-reports/{id}/void` | `PaymentReportController@void` | role+campus |

## /api/v1/pending-swipes

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/pending-swipes` | `PendingSwipeController@index` | role+campus |
| DELETE | `api/v1/pending-swipes/{pendingSwipe}` | `PendingSwipeController@destroy` | role+campus |
| POST | `api/v1/pending-swipes/{pendingSwipe}/assign-student` | `PendingSwipeController@assignStudent` | role+campus |
| POST | `api/v1/pending-swipes/{pendingSwipe}/match` | `PendingSwipeController@match` | role+campus |

## /api/v1/pop

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/pop/machine/operations/requests/{requestId}/dry-run` | `PopOperationController@machineDryRun` | role |
| POST | `api/v1/pop/machine/operations/requests/{requestId}/withdraw` | `PopOperationController@machineWithdraw` | role |
| POST | `api/v1/pop/machine/operations/{operationId}/draft` | `PopOperationController@storeMachineDraft` | role |
| GET | `api/v1/pop/operations/inapp-decline-reviews/{bugId}` | `PopOperationController@pendingLoggedReview` | role+campus |
| POST | `api/v1/pop/operations/inapp-decline-reviews/{bugId}/approvals` | `PopOperationController@approveLoggedReview` | role+campus |
| GET | `api/v1/pop/operations/inapp-logged-reviews/{bugId}` | `PopOperationController@pendingLoggedReview` | role+campus |
| POST | `api/v1/pop/operations/inapp-logged-reviews/{bugId}/approvals` | `PopOperationController@approveLoggedReview` | role+campus |
| POST | `api/v1/pop/operations/requests/{requestId}/approvals` | `PopOperationController@approve` | role+campus |
| POST | `api/v1/pop/operations/requests/{requestId}/dry-run` | `PopOperationController@dryRun` | role+campus |
| GET | `api/v1/pop/operations/requests/{requestId}/status` | `PopOperationController@status` | role+campus |
| POST | `api/v1/pop/operations/reviewed-paid-invoice-charge-alignment/preview` | `PopOperationController@previewPaidInvoiceAlignment` | role+campus |
| GET | `api/v1/pop/operations/reviewed-settled-package-retirement/preview` | `PopOperationController@previewSettledPackageRetirement` | role+campus |
| POST | `api/v1/pop/operations/reviewed-settled-receipt-correction/preview` | `PopOperationController@previewSettledReceiptCorrection` | role+campus |
| POST | `api/v1/pop/operations/{operationId}/draft` | `PopOperationController@storeDraft` | role+campus |

## /api/v1/profiles

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/profiles` | `ProfileController@index` | role+campus |
| POST | `api/v1/profiles` | `ProfileController@store` | role+campus |
| POST | `api/v1/profiles/bulk-teachers` | `ProfileController@bulkTeachers` | role+campus |
| PUT | `api/v1/profiles/{id}` | `ProfileController@update` | role+campus |
| DELETE | `api/v1/profiles/{id}` | `ProfileController@destroy` | role+campus |
| POST | `api/v1/profiles/{id}/campus-links/{campusId}/approve` | `ProfileController@approveCampusLink` | role+campus |
| POST | `api/v1/profiles/{id}/campus-links/{campusId}/reject` | `ProfileController@rejectCampusLink` | role+campus |
| POST | `api/v1/profiles/{id}/reset-password` | `ProfileController@resetPassword` | role+campus |

## /api/v1/recent-unknown-rfids

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/recent-unknown-rfids` | `PendingSwipeController@recentUnknownRfids` | role+campus |

## /api/v1/reports

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/reports/teacher-learning-fill-rates` | `ClassSessionController@directorTeacherLearningFillRates` | role+campus |

## /api/v1/rooms

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/rooms` | `RoomController@index` | role+campus |
| POST | `api/v1/rooms` | `RoomController@store` | role+campus |
| PUT | `api/v1/rooms/{room}` | `RoomController@update` | role+campus |
| DELETE | `api/v1/rooms/{room}` | `RoomController@destroy` | role+campus |

## /api/v1/schedule-audit

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/schedule-audit` | `ScheduleAuditController@index` | role+campus |

## /api/v1/schedule-chain

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/schedule-chain` | `RescheduleChainController@show` | role+campus |
| POST | `api/v1/schedule-chain/apply` | `RescheduleChainController@apply` | role+campus |
| POST | `api/v1/schedule-chain/plan` | `RescheduleChainController@plan` | role+campus |

## /api/v1/schedule-discrepancies

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/schedule-discrepancies` | `ScheduleDiscrepancyController@store` | role+campus |
| GET | `api/v1/schedule-discrepancies` | `ScheduleDiscrepancyController@index` | role+campus |
| GET | `api/v1/schedule-discrepancies/active-for-session` | `ScheduleDiscrepancyController@activeForSession` | role+campus |
| GET | `api/v1/schedule-discrepancies/my` | `ScheduleDiscrepancyController@mine` | role+campus |
| GET | `api/v1/schedule-discrepancies/summary` | `ScheduleDiscrepancyController@summary` | role+campus |
| PUT | `api/v1/schedule-discrepancies/{id}` | `ScheduleDiscrepancyController@updateStatus` | role+campus |
| POST | `api/v1/schedule-discrepancies/{id}/withdraw` | `ScheduleDiscrepancyController@withdraw` | role+campus |

## /api/v1/schedule-import

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/schedule-import/preview` | `ScheduleImportController@preview` | role+campus |

## /api/v1/schedule-sentence

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/schedule-sentence/parse` | `ScheduleSentenceController@parse` | role+campus |

## /api/v1/schedules

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/schedules` | `ScheduleController@index` | role+campus |
| POST | `api/v1/schedules` | `ScheduleController@store` | role+campus |
| POST | `api/v1/schedules/bulk-leave` | `ScheduleController@bulkHolidayLeave` | role+campus |
| POST | `api/v1/schedules/leave-by-session` | `ScheduleController@leaveBySession` | role+campus |
| POST | `api/v1/schedules/leave-cascade-preview` | `ScheduleController@leaveCascadePreview` | role+campus |
| POST | `api/v1/schedules/leave-successor-shift/apply` | `ScheduleLeaveSuccessorShiftController@apply` | role+campus |
| POST | `api/v1/schedules/leave-successor-shift/preview` | `ScheduleLeaveSuccessorShiftController@preview` | role+campus |
| POST | `api/v1/schedules/retro-leave` | `ScheduleController@retroLeave` | role+campus |
| POST | `api/v1/schedules/undo-leave-by-session` | `ScheduleController@undoLeaveBySession` | role+campus |
| PUT | `api/v1/schedules/{schedule}` | `ScheduleController@update` | role+campus |
| DELETE | `api/v1/schedules/{schedule}` | `ScheduleController@destroy` | role+campus |
| POST | `api/v1/schedules/{schedule}/cancel-makeup` | `ScheduleController@cancelMakeup` | role+campus |
| POST | `api/v1/schedules/{schedule}/undo-leave` | `ScheduleController@undoLeave` | role+campus |

## /api/v1/scheduling-notes

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/scheduling-notes` | `RescheduleChainController@indexNotes` | role+campus |
| POST | `api/v1/scheduling-notes` | `RescheduleChainController@storeNote` | role+campus |
| DELETE | `api/v1/scheduling-notes/{id}` | `RescheduleChainController@destroyNote` | role+campus |

## /api/v1/school-merge

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/school-merge` | `SchoolMergeController@merge` | role+campus |
| GET | `api/v1/school-merge/history` | `SchoolMergeController@history` | role+campus |
| GET | `api/v1/school-merge/suggestions` | `SchoolMergeController@suggestions` | role+campus |
| POST | `api/v1/school-merge/{requestId}/undo` | `SchoolMergeController@undo` | role+campus |

## /api/v1/school-names

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/school-names` | `SchoolMergeController@names` | role+campus |

## /api/v1/schools

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/schools` | `SchoolDirectoryController@index` | role+campus |

## /api/v1/season-plan

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/season-plan` | `SeasonPlanController@index` | role+campus |

## /api/v1/student-classes

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/student-classes` | `StudentClassController@index` | role+campus |
| POST | `api/v1/student-classes` | `StudentClassController@store` | role+campus |
| GET | `api/v1/student-classes/export` | `ExportController@studentClasses` | role+campus |
| POST | `api/v1/student-classes/import` | `ImportController@studentClasses` | role+campus |
| GET | `api/v1/student-classes/session-dates` | `StudentClassController@sessionDates` | role+campus |
| POST | `api/v1/student-classes/session-dates` | `StudentClassController@sessionDates` | role+campus |
| POST | `api/v1/student-classes/sync` | `StudentClassController@sync` | role+campus |
| GET | `api/v1/student-classes/{studentClass}` | `StudentClassController@show` | role+campus |
| PUT | `api/v1/student-classes/{studentClass}` | `StudentClassController@update` | role+campus |
| DELETE | `api/v1/student-classes/{studentClass}` | `StudentClassController@destroy` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/add-session` | `StudentClassController@addSession` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/add-session/check` | `StudentClassController@checkAddSession` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/agreed-fee-correction/apply` | `AgreedFeeCorrectionController@apply` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/agreed-fee-correction/preview` | `AgreedFeeCorrectionController@preview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/billing-correction` | `StudentClassController@billingCorrection` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/charge-correction` | `StudentClassController@chargeCorrection` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/confirm-payment` | `StudentClassController@confirmPayment` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/continue-tutoring` | `StudentClassController@continueTutoring` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/contract-amendment` | `ContractAmendmentController@execute` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/contract-amendment/lesson` | `ContractAmendmentController@executeLesson` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/contract-amendment/lesson/preview` | `ContractAmendmentController@previewLesson` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/contract-amendment/preview` | `ContractAmendmentController@preview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/contract-amendment/revert` | `ContractAmendmentController@revert` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/contract-amendment/revert/preview` | `ContractAmendmentController@revertPreview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/convert-to-package` | `CoursePackageController@convertToPackage` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/convert-trial` | `StudentClassController@convertTrial` | role+campus |
| GET | `api/v1/student-classes/{studentClass}/editability` | `StudentClassController@editability` | role+campus |
| GET | `api/v1/student-classes/{studentClass}/invoices` | `StudentClassController@invoices` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/manual-sessions` | `StudentClassController@createManualSession` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/manual-sessions/check` | `StudentClassController@checkManualSession` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/monthly-accounting-correction/preview` | `MonthlyContractCorrectionController@accountingPreview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/monthly-contract-correction/preview` | `MonthlyContractCorrectionController@preview` | role+campus |
| GET | `api/v1/student-classes/{studentClass}/package-conversion-preview` | `CoursePackageController@conversionPreview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/pause` | `StudentClassController@togglePause` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/payment-review/check` | `StudentClassController@paymentReviewCheck` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/purchase-batch` | `StudentClassController@purchaseBatch` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/recover-transfer-sessions` | `StudentClassController@recoverAndTransferSessions` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/refund` | `BillingRefundController@refund` | role+campus |
| GET | `api/v1/student-classes/{studentClass}/refund/preview` | `BillingRefundController@preview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/renew-monthly` | `StudentClassController@renewMonthly` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/renewal-confirm` | `StudentClassController@renewalConfirm` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/renewal-preview` | `StudentClassController@renewalPreview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/sibling-transfer` | `SiblingContractTransferController@store` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/split-contract` | `StudentClassController@splitContract` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/split-contract/preview` | `StudentClassController@splitContractPreview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/start-date` | `StudentClassStartDateController@correct` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/start-date/undo` | `StudentClassStartDateController@undo` | role+campus |
| GET | `api/v1/student-classes/{studentClass}/subject-credit-transfer` | `SubjectCreditTransferController@index` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/subject-credit-transfer` | `SubjectCreditTransferController@apply` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/subject-credit-transfer/preview` | `SubjectCreditTransferController@preview` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/subject-credit-transfer/{transferId}/reverse` | `SubjectCreditTransferController@reverse` | role+campus |
| POST | `api/v1/student-classes/{studentClass}/transfer-sessions` | `StudentClassController@transferSessions` | role+campus |

## /api/v1/student-identities

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/student-identities` | `StudentIdentityController@index` | role+campus |
| POST | `api/v1/student-identities/link` | `StudentIdentityController@link` | role+campus |
| DELETE | `api/v1/student-identities/members/{studentId}` | `StudentIdentityController@unlink` | role+campus |
| PUT | `api/v1/student-identities/{groupId}/access` | `StudentIdentityController@access` | role+campus |
| GET | `api/v1/student-identities/{groupId}/audit` | `StudentIdentityController@audit` | role+campus |

## /api/v1/students

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/students` | `StudentController@index` | role+campus |
| POST | `api/v1/students` | `StudentController@store` | role+campus |
| POST | `api/v1/students/bulk-delete` | `StudentController@bulkDestroy` | role+campus |
| GET | `api/v1/students/export` | `ExportController@students` | role+campus |
| POST | `api/v1/students/import` | `ImportController@students` | role+campus |
| GET | `api/v1/students/{student}` | `StudentController@show` | role+campus |
| PUT | `api/v1/students/{student}` | `StudentController@update` | role+campus |
| DELETE | `api/v1/students/{student}` | `StudentController@destroy` | role+campus |
| GET | `api/v1/students/{student}/active-courses` | `StudentController@activeCourses` | role+campus |
| POST | `api/v1/students/{student}/bind-card` | `StudentController@bindCard` | role+campus |
| DELETE | `api/v1/students/{student}/bind-card` | `StudentController@unbindCard` | role+campus |
| GET | `api/v1/students/{student}/exam-periods` | `SchoolExamPeriodController@forStudent` | role+campus |
| GET | `api/v1/students/{student}/guardians` | `StudentGuardianController@index` | role+campus |
| POST | `api/v1/students/{student}/guardians` | `StudentGuardianController@store` | role+campus |
| PUT | `api/v1/students/{student}/guardians/{studentGuardian}` | `StudentGuardianController@update` | role+campus |
| DELETE | `api/v1/students/{student}/guardians/{studentGuardian}` | `StudentGuardianController@destroy` | role+campus |
| GET | `api/v1/students/{student}/learning-plans` | `StudentLearningPlanController@index` | role+campus |
| POST | `api/v1/students/{student}/learning-plans` | `StudentLearningPlanController@store` | role+campus |
| GET | `api/v1/students/{student}/learning-timeline` | `LearningRecordStudentTimelineController@show` | role+campus |
| GET | `api/v1/students/{student}/line-bindings` | `StudentController@lineBindings` | role+campus |
| DELETE | `api/v1/students/{student}/line-bindings/{binding}` | `StudentController@removeLineBinding` | role+campus |
| GET | `api/v1/students/{student}/line-pairing-codes` | `StudentController@linePairingCodes` | role+campus |
| POST | `api/v1/students/{student}/line-pairing-codes` | `StudentController@issueLinePairingCode` | role+campus |
| DELETE | `api/v1/students/{student}/line-pairing-codes/{code}` | `StudentController@revokeLinePairingCode` | role+campus |
| GET | `api/v1/students/{student}/recent-held-lessons` | `StudentController@recentHeldLessons` | role+campus |
| GET | `api/v1/students/{student}/study-classmates` | `StudentStudyTaskBulkController@classmates` | role+campus |
| GET | `api/v1/students/{student}/study-tasks` | `StudentStudyTaskController@index` | role+campus |
| POST | `api/v1/students/{student}/study-tasks` | `StudentStudyTaskController@store` | role+campus |
| POST | `api/v1/students/{student}/study-tasks/copy-week` | `StudentStudyTaskBulkController@copyWeek` | role+campus |

## /api/v1/study-tasks

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| PATCH | `api/v1/study-tasks/{task}` | `StudentStudyTaskController@update` | role+campus |
| DELETE | `api/v1/study-tasks/{task}` | `StudentStudyTaskController@destroy` | role+campus |
| POST | `api/v1/study-tasks/{task}/apply-to-students` | `StudentStudyTaskBulkController@applyToClassmates` | role+campus |

## /api/v1/subjects

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/subjects` | `SubjectController@store` | role+campus |
| GET | `api/v1/subjects` | `SubjectController@index` | role+campus |
| PUT | `api/v1/subjects/{id}` | `SubjectController@update` | role+campus |
| DELETE | `api/v1/subjects/{id}` | `SubjectController@destroy` | role+campus |

## /api/v1/subjects-public

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/subjects-public` | `SubjectController@indexPublic` | public |

## /api/v1/substitutes

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/substitutes/recent` | `SubstituteController@recent` | role+campus |

## /api/v1/swipe-photo

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/swipe-photo` | `SwipeRfidController@photo` | public |
| GET | `api/v1/swipe-photo/{campus}/{file}` | `SwipeRfidController@showPhoto` | public |

## /api/v1/swipe-rfid

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/swipe-rfid` | `SwipeRfidController@swipe` | public |
| GET | `api/v1/swipe-rfid/health` | `SwipeRfidController@health` | public |

## /api/v1/system

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/system/settings/campus-partners` | `CampusPartnerSettingController@show` | role |
| PUT | `api/v1/system/settings/campus-partners` | `CampusPartnerSettingController@update` | role |
| GET | `api/v1/system/settings/substitute-undo` | `SubstituteController@getUndoSetting` | role+campus |
| PUT | `api/v1/system/settings/substitute-undo` | `SubstituteController@setUndoSetting` | role+campus |
| GET | `api/v1/system/trust-summary` | `SystemTrustController@summary` | role+campus |

## /api/v1/teacher-attendance

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/teacher-attendance` | `TeacherAttendanceController@index` | role+campus |
| POST | `api/v1/teacher-attendance/clock` | `TeacherAttendanceController@clock` | role+campus |
| GET | `api/v1/teacher-attendance/correction-requests` | `TeacherAttendanceController@correctionRequests` | role+campus |
| POST | `api/v1/teacher-attendance/correction-requests/{id}/decide` | `TeacherAttendanceController@decideCorrection` | role+campus |
| GET | `api/v1/teacher-attendance/export` | `TeacherAttendanceController@export` | role+campus |
| GET | `api/v1/teacher-attendance/export-monthly` | `TeacherAttendanceController@exportMonthly` | role+campus |
| POST | `api/v1/teacher-attendance/month-close` | `TeacherAttendanceController@closeMonth` | role+campus |
| POST | `api/v1/teacher-attendance/month-reopen` | `TeacherAttendanceController@reopenMonth` | role+campus |
| GET | `api/v1/teacher-attendance/monthly` | `TeacherAttendanceController@monthly` | role+campus |
| GET | `api/v1/teacher-attendance/today` | `TeacherAttendanceController@today` | role+campus |
| GET | `api/v1/teacher-attendance/unclosed` | `TeacherAttendanceController@unclosed` | role+campus |
| GET | `api/v1/teacher-attendance/work-sheets` | `TeacherWorkSheetController@show` | role+campus |
| POST | `api/v1/teacher-attendance/work-sheets` | `TeacherWorkSheetController@store` | role+campus |
| GET | `api/v1/teacher-attendance/work-sheets/staff` | `TeacherWorkSheetController@staff` | role+campus |
| POST | `api/v1/teacher-attendance/{id}/adjust` | `TeacherAttendanceController@adjust` | role+campus |
| POST | `api/v1/teacher-attendance/{id}/correction-request` | `TeacherAttendanceController@requestCorrection` | role+campus |

## /api/v1/teacher-leaves

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| POST | `api/v1/teacher-leaves/batch-substitute` | `TeacherLeaveController@batchSubstitute` | role+campus |
| POST | `api/v1/teacher-leaves/preview` | `TeacherLeaveController@preview` | role+campus |

## /api/v1/teacher_branches

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/teacher_branches` | `TeacherBranchController@index` | role+campus |
| POST | `api/v1/teacher_branches` | `TeacherBranchController@store` | role+campus |
| DELETE | `api/v1/teacher_branches` | `TeacherBranchController@destroy` | role+campus |

## /api/v1/teachers

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/teachers` | `Closure` | role+campus |
| GET | `api/v1/teachers/availability` | `SubstituteController@availabilityBatch` | role+campus |
| GET | `api/v1/teachers/{id}/availability` | `SubstituteController@availability` | role+campus |

## /api/v1/teaching-logs

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/teaching-logs/missing` | `TeachingLogController@missing` | role+campus |

## /api/v1/telegram

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/telegram/bindings` | `TelegramBindingReviewController@index` | role+campus |
| POST | `api/v1/telegram/bindings/unbind` | `TelegramBindingReviewController@unbind` | role+campus |
| POST | `api/v1/telegram/webhook/{code}` | `TelegramWebhookController@handle` | public |

## /api/v1/temp-rfid

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/temp-rfid` | `TempRfidController@show` | role+campus |
| POST | `api/v1/temp-rfid/consume` | `TempRfidController@consume` | role+campus |

## /api/v1/triage

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/triage/bug-reports` | `TriageBugReportController@index` | auth |
| GET | `api/v1/triage/bug-reports/{id}` | `TriageBugReportController@show` | auth |
| GET | `api/v1/triage/bug-reports/{id}/attachments/{attachmentId}` | `TriageBugReportController@attachment` | auth |
| GET | `api/v1/triage/db` | `TriageDbReadController@tables` | auth |
| GET | `api/v1/triage/db/{table}` | `TriageDbReadController@rows` | auth |
| GET | `api/v1/triage/fulltime-campus-hours` | `TriageFulltimePayrollController@campusHours` | auth |
| GET | `api/v1/triage/fulltime-payroll` | `TriageFulltimePayrollController@show` | auth |
| GET | `api/v1/triage/school-names` | `TriageSchoolNamesController@show` | auth |
| GET | `api/v1/triage/settled-receipt-check` | `TriageDbReadController@settledReceiptCheck` | auth |
| GET | `api/v1/triage/student-classes/{id}/billing-snapshot` | `TriageBillingSnapshotController@show` | auth |

## /api/v1/trial-holds

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/trial-holds` | `TrialHoldController@index` | role+campus |
| POST | `api/v1/trial-holds` | `TrialHoldController@store` | role+campus |
| POST | `api/v1/trial-holds/{trialHold}/cancel` | `TrialHoldController@cancel` | role+campus |

## /api/v1/truefit

| Method | URI | Action | Auth |
|--------|-----|--------|------|
| GET | `api/v1/truefit/diagnoses` | `TrueFitController@showDiagnosis` | role+campus |
| POST | `api/v1/truefit/diagnoses` | `TrueFitController@upsertDiagnosis` | role+campus |
| GET | `api/v1/truefit/lesson-preps` | `TrueFitController@showLessonPrep` | role+campus |
| POST | `api/v1/truefit/lesson-preps/generate` | `TrueFitController@generateLessonPrep` | role+campus |
| GET | `api/v1/truefit/mastery-evidence` | `TrueFitController@showMasteryEvidence` | role+campus |
| POST | `api/v1/truefit/mastery-evidence` | `TrueFitController@upsertMasteryEvidence` | role+campus |
| GET | `api/v1/truefit/material-units` | `TrueFitController@materialUnits` | role+campus |
| GET | `api/v1/truefit/observations` | `TrueFitController@showObservation` | role+campus |
| POST | `api/v1/truefit/observations` | `TrueFitController@upsertObservation` | role+campus |
| GET | `api/v1/truefit/remediations` | `TrueFitController@showRemediation` | role+campus |
| POST | `api/v1/truefit/remediations` | `TrueFitController@upsertRemediation` | role+campus |
| GET | `api/v1/truefit/student-context` | `TrueFitController@studentContext` | role+campus |
| GET | `api/v1/truefit/today-sessions` | `TrueFitController@todaySessions` | role+campus |
