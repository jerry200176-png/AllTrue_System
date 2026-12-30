import { defineConfig } from 'vitest/config';
import vue from '@vitejs/plugin-vue';
import path from 'path';

// 元件單元測試設定（#729）。
// 範圍刻意只含 design-system 共用元件 + 其 __tests__，
// 不與 src/lib/*.test.js（node:assert 純函式測試，由 `npm run test:lib-node` 跑）混在一起。
// 凡是 `from 'vitest'` 的測試檔必須列在 include（scripts/tests/frontend-test-coverage.guard.test.mjs 會擋漏列）。
export default defineConfig({
  plugins: [vue()],
  resolve: { alias: { '@': path.resolve(__dirname, 'src') } },
  test: {
    environment: 'jsdom',
    include: [
      'src/components/**/__tests__/**/*.test.js',
      'src/composables/**/__tests__/**/*.test.js',
      'src/lib/tokenContrast.test.js',
      'src/lib/courseListSnapshot.test.js',
      'src/lib/teacherTodayAttendance.test.js',
      'src/lib/missingPunchSheet.test.js',
      'src/lib/classSessionsApi.beforeContractStart.test.js',
      'src/lib/directorHomeCards.test.js',
      'src/lib/billRows.test.js',
      'src/lib/billingGuide.test.js',
      'src/lib/scheduleWarnings.test.js',
      'src/lib/scheduleSentence.test.js',
      'src/lib/directorAssistant.test.js', 'src/lib/assistantRequests.test.js', 'src/lib/assistantModel.test.js',
      'src/lib/scheduleBlockers.test.js',
      'src/lib/billingDocState.test.js',
      'src/lib/studentBillingRowsList.test.js',
      'src/lib/learningRecordSessionPolicy.test.js',
      'src/lib/authedFetch.test.js',
      'src/lib/statusLabelLength.test.js',
      'src/lib/navigationRegistry.test.js',
      'src/lib/bugResolveReply.test.js',
      'src/components/students/IdentityLinkModal.test.js',
      'src/lib/adoptionTelemetry.test.js',
      'src/lib/batchResultSummary.test.js',
      'src/lib/courseLessonCountLabel.test.js',
      'src/lib/paymentStatus.test.js',
      'src/lib/sharedPoolNotice.test.js',
      'src/lib/studentCourseSessionDisplay.test.js',
      'src/lib/studentSchoolGrade.test.js',
      'src/lib/learningPlanGantt.test.js',
      'src/lib/studyWeek.test.js',
      'e2e/fixtures/readOnlyAppGuard.test.js',
      'e2e/fixtures/classSessionReadResponder.test.js',
      'e2e/fixtures/calendarDrawnCards.test.js',
    ],
    globals: false,
    coverage: {
      provider: 'v8',
      include: ['src/components/design-system/**/*.vue'],
      reporter: ['text-summary', 'json-summary'],
      reportsDirectory: './coverage/unit',
      // Coverage ratchet (#731): CI fails if any metric drops below these thresholds.
      // Bump these values when coverage improves to lock in the gain.
      thresholds: {
        statements: 70,
        branches: 60,
        functions: 70,
        lines: 70,
      },
    },
  },
});
