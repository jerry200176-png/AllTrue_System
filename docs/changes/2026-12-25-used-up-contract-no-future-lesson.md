## 2026-12-25 — fix(scheduling): 堂數用完的合約不再自動排未來的課（in-app #685，#6576）
<!-- release-notes: silent_ship=silent-2026-12-25-used-up-contract-no-future-lesson -->
<!-- silent-reason: 全系統只有 3 張合約遇到，畫面與操作不變；回報的主任另外在系統內回覆 -->
- 起因：舊合約 12 堂已用完，未來卻還有一堂「已排」，擋住主任把新合約的課排進同一時段。
- 每晚 03:45 的向前排課只看合約上存的剩餘堂數，這個數字可能比實際上課紀錄慢；當日課表的自動補排只數堂次列，漏算「有扣堂簽到、沒有堂次」的用量。兩處現在共用同一條上限 `ContractScheduleQuota::lessonsLeft()`：購買堂數減去實際用量（分不清是不是同一堂時一律當作已用，寧可少排），再扣掉已排或還沒點名的堂次（`roomForNewLessons()`）。當日預覽用同一個數字。
- 防再犯：`UsedSessions` 的重算取「各來源最大值」，不是去重後的總數，所以不能直接當作還能排幾堂。自動排課一律問 `ContractScheduleQuota`；重算與扣堂規則本身沒有改。
- 只管堂數制、不在方案內的合約；共用方案與月結規則不變。主任手動排課、調課、請假順延不變。
- 夜間檢查多一個只觀察的數字 `used_up_contract_with_future_lesson`：堂數用完、未結案、今天起仍有「已排」堂次的合約數。看實際用量，也看合約上存的數字；`counter_behind` 是其中存的數字還沒跟上的張數。`contract_schedule_occupancy` 只看一對一，而且把多排與少排加在一起，看不出這一種。
- 沒有涵蓋：先排好未來的課，之後才補登一堂而用完的情況，那堂不會自動取消，由上面的夜間數字顯示。這次不改既有資料（既有的堂次已另外人工處理，見 #6576）。
- 驗證：`ForwardSessionGenerationTest`、`ExtendSessionsEndedUnmarkedLessonsTest`、`DirectorTodaySessionsReadTest`、`VerifyBugReproductionsTest`。
- 回滾：還原這個 PR；沒有資料庫變更。
