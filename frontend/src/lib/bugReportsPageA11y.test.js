import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { isCurrentListRequest, shouldShowInitialListSkeleton } from './listRefreshState.js';

const source = readFileSync(new URL('../pages/BugReportsPage.vue', import.meta.url), 'utf8');
const appSource = readFileSync(new URL('../App.vue', import.meta.url), 'utf8');

assert.match(source, /<TabsRoot[^>]*activation-mode="manual"[^>]*@update:model-value="selectPageTab"/);
assert.match(source, /<TabsList\s+v-if="isSuperAdmin"[^>]*aria-label="意見與建議與家長回饋"/);
assert.match(source, /role="group"\s+aria-label="意見與建議狀態篩選"/);
assert.match(source, /<Button\s+v-for="\[value, label\] in quickFilters"[^>]*:aria-pressed="quickFilter === value"/);
assert.match(source, /focusBugId: \{ type: \[Number, String\], default: null \}/);
assert.match(source, /lastFocusedBugId/);
assert.match(appSource, /function clearBugNavigationContext\(\) \{\s+focusBugId\.value = null;\s+\}/);
assert.match(appSource, /if \(page !== 'bugs'\) clearBugNavigationContext\(\);/);
assert.equal(isCurrentListRequest(2, 2), true);
assert.equal(isCurrentListRequest(1, 2), false);
assert.equal(shouldShowInitialListSkeleton(true, []), true);
assert.equal(shouldShowInitialListSkeleton(true, [{ id: 1 }]), false);

console.log('bugReportsPageA11y.test.js: ok');
