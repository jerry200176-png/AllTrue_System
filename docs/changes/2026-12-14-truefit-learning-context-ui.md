<!-- release-notes: staff_update=staff-2026-12-14-truefit-learning-context-ui -->

## 2026-12-14 — TrueFit 課堂階段串接既有學習脈絡面板（Refs #6223）

### 變更摘要
- `frontend/src/lib/truefitStudentContextApi.js`：唯讀讀取 `GET /api/v1/truefit/student-context`（支援 `AbortSignal`）。
- `frontend/src/components/truefit/TrueFitStudentContextPanel.vue`：於 TrueFit 五個課堂階段呈現既有評量、同科段考、學習計畫／每週任務、先前 TrueFit 診斷補強，並提供返回「課表與評量」「段考成績」連結。
- `frontend/src/pages/TrueFitApp.vue`：於課堂階段掛載 `TrueFitStudentContextPanel`。
