## 2026-12-26 — feat(director): 主任助理聽不懂時可以問模型，先做後端 (#6468)
<!-- release-notes: silent_ship=silent-2026-12-26-assistant-model-parse -->
<!-- silent-reason: 只有後端，畫面還沒接，也還沒設金鑰；教職員看不到任何改變 -->

- 新端點 `POST /api/v1/schedule-sentence/parse`：把遮過的句子送 OpenAI，只收固定格式的回答。不改任何資料，不存、不記錄句子。
- 送出前只留排課用語、日期和時間；學生、老師、科目換成代號，其他字全部拿掉。
- 沒有金鑰就是關的。每月有次數與用量上限；逾時、出錯、格式不對都當作聽不懂。
- 總部可以從 `GET /api/v1/admin/assistant-model-usage` 看本月用量、上限和最近一次錯誤。
- 沒有新資料表。負責人要設定的名稱和個資說明在 `docs/REF_ASSISTANT_MODEL.md`。
- 驗證：`ScheduleSentenceModelTest`（不連外）。還沒用真的金鑰試過。
