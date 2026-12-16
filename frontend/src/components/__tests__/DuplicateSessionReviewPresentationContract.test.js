import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const frontendRoot = resolve(__dirname, '../..');
const page = readFileSync(resolve(frontendRoot, 'pages/DuplicateSessionReviewPage.vue'), 'utf8');
const reviewStore = readFileSync(resolve(frontendRoot, 'composables/useDuplicateReview.js'), 'utf8');
const reviewApi = readFileSync(resolve(frontendRoot, 'lib/duplicateReviewApi.js'), 'utf8');

describe('DuplicateSessionReviewPage presentation contract', () => {
  it('uses the shared, accessible states without adding a request path', () => {
    expect(page).toContain("import AtSkeleton from '../components/design-system/AtSkeleton.vue';");
    expect(page).toContain("import AtInlineAlert from '../components/design-system/AtInlineAlert.vue';");
    expect(page).toContain("import AtEmpty from '../components/design-system/AtEmpty.vue';");
    expect(page).toContain('<AtSkeleton v-if="loading" :rows="6" />');
    expect(page).toContain('title="無法載入重複課程審核"');
    expect(page).toContain('title="沒有待審核的重複課程時段"');
    expect(page).toContain('min-height: 44px;');
    expect(page).not.toContain('fetch(');
    expect(page).not.toContain('/api/v1/admin/duplicate-sessions');
  });

  it('keeps the existing decision payload and execution endpoint unchanged', () => {
    expect(reviewStore).toContain('const result = await patchP2ReviewGroup(g.id, {');
    expect(reviewStore).toContain('keep_student_class_id: d.keepScId,');
    expect(reviewStore).toContain('reason: d.reason || undefined,');
    expect(reviewApi).toContain("method: 'PATCH'");
    expect(reviewApi).toContain("/admin/duplicate-sessions/p2-review/${encodeURIComponent(groupId)}");
    expect(reviewApi).toContain('body: JSON.stringify({ keep_student_class_id, reason, session_ids })');
    // in-app 657: the save carries the sessions the director saw, compared under the server lock.
    expect(reviewStore).toContain('session_ids: (g.sides || []).flatMap((side) => side.session_ids || []),');
  });

  it('labels shared-package groups (in-app #316) without hiding any row', () => {
    expect(page).toContain("import AtBadge from '../components/design-system/AtBadge.vue';");
    expect(page.match(/v-if="g\.is_shared_package"/g)).toHaveLength(4); // badge + sr-only text, desktop + mobile
    expect(page).toContain('label="多科共用"');
    expect(page).toContain('可能是刻意安排');
    expect(page).toContain('v-for="g in filteredGroups"');
  });

  it('lists ghost pairs read-only with a manual-review note and no keep choice (in-app 657)', () => {
    expect(page.match(/v-if="g\.manual_review"/g)).toHaveLength(4); // badge + note, desktop + mobile
    expect(page).toContain('label="需人工處理"');
    expect(page).toContain('請聯絡系統管理員處理這組');
    expect(page.match(/class="dsr-radio-label" v-if="!g\._submitted && !g\.manual_review && side\.can_keep !== false"/g)).toHaveLength(2);
    expect(page.match(/@change="setDecision\(g, side\.student_class_id\)"/g)).toHaveLength(2);
  });
});
