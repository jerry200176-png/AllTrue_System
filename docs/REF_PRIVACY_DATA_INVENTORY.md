# PII 資料地圖與保存/刪除政策盤點（#889）

> 目的：盤點系統實際儲存哪些學生/家長/老師個資、存在哪張表、目前有沒有保存期限或刪除機制，對標 GDPR/PDPA 的 data inventory / data minimization 要求。
> 方法：唯讀盤點 `backend/database/migrations/*.php`（168 個檔案）+ 交叉比對 `app/Http/Controllers`、`app/Services`、`app/Console/Commands`、`config/filesystems.php`。**不涉及任何寫入、刪除、或帳號變更**。
> 這是程式碼可驗證的部分；供應商合約層（LINE/Sentry 等資料處理協議）不在此範圍，見 `docs/REF_VENDOR_RISK_REGISTER.md`（#892）。

## 1. 直接識別資料（學生／家長／老師／職員）

| 資料表 | PII 欄位 | 用途 | 保存/刪除機制 |
|---|---|---|---|
| `Student` | `name`、`SchoolName`、`RFID`、`LineID`、`TelegramID`/`1`/`2`、`Phone`、`parent_name`、`parent_phone`、`notes`（自由文字） | 核心學生資料 | 由 `StudentController::purgeStudentRecords()`（`app/Http/Controllers/StudentController.php:230-344`）硬刪除，經 `destroy()`/`bulkDestroy()` 觸發。**無 soft-delete 欄位、無排程自動清除、無「退學封存」流程**——只有主任明確操作才會刪除。 |
| `admission_inquiries` | encrypted `parent_name`／`parent_phone`／`student_name`／`school_name`／`public_notes`／`staff_notes`；keyed `*_hash` for dedupe | 公開問班 prospect（試聽前非 Student） | Feature-flagged dark launch；**無排程 purge**；retention／activation 需 Founder GO（見 RFC_ADMISSIONS_FUNNEL_V1）。List API 遮罩；audit 不寫明文。 |
| `Teacher` | `T_Name`、`Phone`、`RFID`、`LineID`、`TelegramID`/`1`/`2` | 核心老師資料 | 未發現任何刪除/保存邏輯。 |
| `User` | `LoginName`、`Name`、`phone`、`AvatarUrl` | 登入身分（老師/職員/管理員帳號） | 未發現刪除/匿名化邏輯；`CheckInactiveUsers` 只發提醒，不停用/刪除帳號。 |

## 2. 聯絡/關係資料

| 資料表 | 欄位 | 說明 |
|---|---|---|
| `Student.parent_name` / `parent_phone` | 監護人識別資料 | 沒有獨立的緊急聯絡人表；隨學生刪除一起清除。 |
| `student_line_bindings` | `line_user_id`、`student_id`、`campus_id`、`verified_at` | 家長 LINE 帳號綁定學生，用於通知。✅ `#5736`（`8dc07bbba`）起已納入 `StudentController::purgeStudentRecords()` 隨學生刪除一併清除。 |
| `parent_binding_attempts` | `phone_fingerprint`、`student_id`、`campus_id` 等 | 家長綁定嘗試的 append-only 觀察紀錄（migration 註解明確標示「非驗證真相」）。✅ `#5421` 起由 `privacy:prune-logs` 每日清除逾 90 天紀錄。 |
| `line_parent_messages` | `line_user_id`、`student_ids`、`body`（家長傳來的文字，自由文字）、`reply_body`（主任按送出的回覆，可能含學生姓名、課表、堂數、待繳金額）、`handled_by`（按的人） | 家長在分校 LINE 官方帳號一對一傳來的文字（`#6440`），用途：主任回覆、找出看不懂的說法。各分校開關預設關閉，只有新店、大安、木柵、興隆試辦時打開；`privacy:prune-logs` 沒排程時，開關打開也不會存。**存什麼、為什麼**：分校＋LINE 訊息 ID（去重、收回）、傳送時間（算 90 天）、遮過的文字（主任看懂家長在問什麼）；已綁定的人另存 LINE 識別碼和本分校學生 ID（主任回覆給對的人）。沒綁定的人只存遮過的文字，不存 LINE 識別碼，文字裡本分校學生的姓名也換成〔姓名〕。存之前把電話、驗證碼、6 位以上數字、16 碼代碼、信箱換成〔號碼〕〔代碼〕〔信箱〕；綁定指令、群組、貼圖和圖片不存。**認不出來的會留著**：已綁定的人寫的姓名、不在本分校名單上的姓名或小名、用中文字寫的號碼、句子裡沒標明是驗證碼的 4～5 位數字、看起來像時段的 8 碼市話（例如 2311-2222）、其他自由敘述。✅ 全部列（含沒綁定的人）90 天由 `privacy:prune-logs` 清除；家長收回訊息時立即清空，只留訊息 ID 和時間（開關關閉時收到的收回也留，之後開啟再重送也存不回來）；刪除學生時，寄件人名下含該生的訊息由 `StudentController::purgeStudentRecords()` 同樣清空，避免 LINE 重送又存回來。**開啟任何分校前，要先告知家長。** 回覆和原訊息存在同一列，一起在 90 天時刪除；家長收回訊息或刪除學生時也一起清空。稽核紀錄只記誰按了送出和有沒有送到，不含文字。總部（super_admin）在「分校健康」看兩週內的統計：只有數字和固定的主題詞，不含家長寫的任何文字、分校或識別碼。**主任 AI（`#6797`）**：唯讀工具 `director_secretary` 只回傳遮罩姓名、編號和話題（排課、請假、補課、費用）與多久前，不回傳訊息原文、LINE 識別碼或回覆內容。 |
| `ParentSession` | `StudentID`、`TokenHash`、`ExpiresAt` | 家長入口 session token。已包含在 purge 流程內；`2026_07_24_130000` migration 也已全域過期未驗證的 session（已修復的 P0 隱私事故先例）。 |

## 3. 上傳檔案（頭像／bug 附件／聊天附件）

| 功能 | 欄位 | 儲存方式 | 公開/受保護 |
|---|---|---|---|
| `User.AvatarUrl` | 路徑字串 | `Storage::disk('public')`（經 `PublicAvatarUrl::forBrowser()` 避免直接暴露原始儲存路徑）；替換或清除頭像即時刪除原檔，`privacy:prune-logs` 每日清除未被引用的孤兒頭像檔（`#6278`） | ✅ **已訂保存與刪除規則**：僅含使用者頭像，替換／清除即刪，離職或孤兒檔由每日排程清除 |
| `bug_report_attachments` | `stored_path`、`original_name`、`mime_type`、`size` | ✅ `#5746`（`a8b0d7215`）起新上傳改存私有 `local` disk（`storage/app/bug-reports`）並納入 `scripts/gdrive-backup-sync.sh` 異地備份 | ✅ **受保護**：新附件僅透過 30 分鐘相對簽章 URL 存取（`Cache-Control: private, max-age=300`、`nosniff`、非圖片強制下載）；2026-11-28 前既有 `public` disk 舊檔保留讀取／刪除 fallback，待後續遷移 |
| `chat_messages.media_url` | 路徑字串 | ✅ `#5747`（`34ae00283`）起新上傳改存私有 `local` disk（`storage/app/chat-attachments`）並納入 `scripts/gdrive-backup-sync.sh` 異地備份 | ✅ **受保護**：新附件僅透過 30 分鐘相對簽章 URL＋權限驗證續簽（`/attachment-url`）存取，軟刪除訊息立即回傳 `404`；2026-11-28 前既有 `public` disk 舊檔保留讀取／清除 fallback，待後續遷移 |
| `LearningRecord.AttachmentUrl` | 路徑字串 | ✅ 已驗證（2026-11-28）：`LearningRecordController.php` 僅存驗證過的 `https?://` 或站內相對 URL 字串，未透過 `Storage::disk('public')` 上傳本機檔案 | 非檔案上傳（URL 驗證已覆蓋，見 #3824） |

**2026-11-29 狀態更新：高風險的 bug 回報截圖（`#5746`）與聊天附件（`#5747`）新上傳皆已改存私有 `local` disk 並以 30 分鐘相對簽章 URL 控管存取，且納入異地備份；剩餘公開 disk 項目為使用者頭像（`User.AvatarUrl`）以及 2026-11-28 前既有舊附件的相容 fallback。**

## 4. 敏感操作資料

| 資料表 | 內容 | 保存機制 |
|---|---|---|
| `StudentSingIn` / `TeacherSingIn` | RFID 刷卡時間戳、`Memo` 自由文字 | 僅隨學生/老師刪除清除，無獨立保存期限 |
| `teacher_signin_correction_requests` | 老師申請更正打卡的原時間、申請時間、原因、主任退回原因（自由文字） | 無獨立保存期限，與補卡紀錄同樣留作出勤更正依據（#6558） |
| `assistant_sentences` | **不存句子，也不存誰打的。** 只有固定選項與是／否：要做什麼（請假、老師請假、調課、換老師、找時段、開哪一頁、聽不懂…）、有沒有認出學生、日期寫法、有沒有寫時間、有沒有提到老師或科目、聽懂了沒、打開什麼、結果，加上分校、角色、日期（只到日）。用途：算句數與聽懂比例、看哪一類要加規則 | ✅ 保存 180 天，`privacy:prune-logs` 每日清除（表還沒建好時跳過）。句子不離開瀏覽器，伺服器只收固定選項，所以刪除學生時沒有東西要清。分校只有一位主任時，看得出那位主任哪天用過幾次（#6468） |
| 主任助理接模型（不存成資料表） | 送給 OpenAI 的只有遮過的一句話；姓名、電話、認不得的字送出前拿掉 | 主任打的句子規則看不懂時才送（`#6468`），瀏覽器先把句子和本分校的學生、老師、科目名單送到我們的伺服器，名單不離開伺服器。沒設金鑰就不送。我們不存句子；送什麼、對方留多久見 `docs/REF_ASSISTANT_MODEL.md`。 |
| `PendingSwipe` | `RFID`、`Payload` | ✅ **有保存機制**：`PrunePendingSwipes` command 清除 30 天以上舊資料（`#5421` 後與 `privacy:prune-logs` 同為排程式資料保存清除機制） |
| `chat_messages` | `body`、`media_url` | 全庫**唯一**有 soft-delete 的表（手動維護的 `deleted_at`，非 Eloquent `SoftDeletes`）；✅ `#5421` 起軟刪除逾 30 天由 `privacy:prune-logs` 清除文字與附件檔（`#5747` 擴充為同時清除 `local` 與 `public` 雙磁碟附件） |
| `LearningRecord.Content`/`Progress`/`Comment` 等 | 老師對特定學生的自由文字備註 | 僅隨學生刪除清除 |
| `learning_record_teacher_comments`、`learning_record_feedbacks`、`learning_record_feedback_replies`、`feedback_push_log`、`parent_feedback`、`parent_feedback_replies` | 綁定 `student_id`／學習紀錄的自由文字互動紀錄 | ✅ `#5736`（`8dc07bbba`）起全數納入 `StudentController::purgeStudentRecords()`，刪除學生時同步清除（共 7 張孤兒個資表，含 `student_line_bindings`） |
| `Invoice`/`InvoiceItem`/`Payment` | `Amount`、`Note` | 已包含在刪除流程，但無獨立的財務紀錄法定保存政策 |

## 5. 與個資存取相鄰的驗證機密

| 資料表 | 欄位 | 說明 |
|---|---|---|
| `User.PSW` | 密碼雜湊 | `2026_02_14_000001_add_security_improvements.php` 曾**批次把既有明文密碼轉雜湊**——歷史上真的發生過明文密碼事故，現已修復，僅作為先例記錄 |
| `User.pin_hash` 等 | 二次 PIN 驗證（敏感頁面） | 見 #769；鎖定計數器故意存 DB 而非 cache |
| `auth_tokens` | Bearer token、`expires_at` | session/auth token store |
| `password_reset_requests` | `account_input`、`requested_ip`、`request_note` | 含原始帳號 + IP（本身即個資）；✅ `#5421` 起由 `privacy:prune-logs` 每日清除逾 30 天紀錄 |
| `user_login_activities` | `ip_address`、`user_agent`、`device_label` | 登入稽核軌跡（IP/裝置指紋屬多數隱私法規定義的個資）；✅ `#5421` 起由 `privacy:prune-logs` 每日清除逾 1 年紀錄 |

## 跨分校資料範圍（洩漏風險）

系統**沒有** Eloquent global scope 或 DB 層級的租戶隔離，`CampusID` 範圍完全靠每個 request 手動執行：
- `AttachAuthUser` middleware 從 `UserCampus` 設定 `auth_campus_ids`。
- `RequireCampus` middleware 只擋「零分校」的使用者，**不會過濾查詢結果**。
- 個別 controller（如 `StudentController::destroy`）必須自己記得檢查 `CampusID` 是否在允許清單內——這正是 `RequireCampus` docblock 警告的「empty campus_ids = 存取全部」模式；緩解措施只處理了「空清單」這個特例，任何 list/search endpoint 只要忘記加 `CampusID` 篩選，就可能跨分校洩漏個資。
- `TeacherScopeService` 管的是科目/年級教學權限範圍，**不是**分校資料隔離機制，兩者不可混淆。
- 上述所有帶 `CampusID`/`campus_id` 的個資表（`Student`、`Teacher`、`StudentSingIn`、`TeacherSingIn`、`chat_threads`、`bug_reports`、`parent_feedback`、`student_line_bindings`、`learning_record_*`）的安全性完全取決於每個 controller 自己有沒有加篩選——建議把這些表上的 list/export endpoint 都列進一次專門的 scoping 稽核。

## 保存期限（Founder 2026-11-17，#889 選項 A）

| 資料 | 保存 | 到期做什麼 | 執行 |
|---|---|---|---|
| 帳單、收款、收據 | 10 年（商業會計法：帳簿 10 年、憑證 5 年） | 不刪 | — |
| 學生姓名、電話、家長、LINE | 停課滿 2 年 | 去識別化，帳務紀錄留著 | 2026-11-17 試跑 0 人符合（最早 2027-10），2027-09 前實作並先送試跑名單給 Founder 核准 |
| 登入紀錄 `user_login_activities` | 1 年 | 刪除 | `privacy:prune-logs` 每天 03:05 |
| 主任助理的句型 `assistant_sentences`（#6468；不含句子與姓名） | 180 天 | 刪除 | 同上 |
| 密碼重設 `password_reset_requests` | 30 天 | 刪除 | 同上 |
| 家長綁定嘗試 `parent_binding_attempts` | 90 天（`parent-binding:report` 最多查 90 天） | 刪除 | 同上 |
| 家長的 LINE 訊息 `line_parent_messages`（`#6440`，2026-12-26 選項 A） | 90 天 | 刪除 | 同上 |
| 已刪除的聊天訊息 `chat_messages` | 刪除後 30 天 | 清掉文字與附件檔，留「已刪除」那一列 | 同上 |
| 舊公開磁碟附件（`bug-reports/*`、`chat-attachments/*`） | 遷移至私有 `local` disk | SHA-256 核對後刪除 `public` 副本（跳過既有 `/storage/` 絕對路徑） | `privacy:prune-logs` 每天 03:05（`#6278`） |
| 孤兒頭像檔（`public/avatars/*`） | 不再被任何 `User.AvatarUrl` 引用即清除 | 清除或替換時即時刪原檔；孤兒檔每日清除 | `AuthController`＋`privacy:prune-logs`（`#6278`） |
| RFID 待處理刷卡 `PendingSwipe` | 30 天 | 刪除 | `rfid:prune-pending`（既有） |

## 缺口總結（2026-11-29 狀態與優先處理順序）

1. **上傳檔案改私有 disk（高風險項目已上線 `#5746`/`#5747`）**——bug 附件與聊天附件新上傳已全面改存私有 `local` disk＋30 分鐘相對簽章 URL＋異地備份；剩餘待追蹤項目為 2026-11-28 前既有 `public` disk 舊檔遷移，以及使用者頭像（`User.AvatarUrl`）仍採公開 disk。
2. **學生刪除孤兒個資清除（已上線 `#5736`）**——`StudentController::purgeStudentRecords()` 現已原子清除全部 7 張關聯個資表（`student_line_bindings`、`parent_feedback`／`parent_feedback_replies`、`learning_record_teacher_comments`、`learning_record_feedbacks`／`learning_record_feedback_replies`、`feedback_push_log`）。
3. **保存期限政策（2026-11-17 已定案並上線 `#5421`／`#5747`）**——登入活動（1 年）、密碼重設（30 天）、家長綁定嘗試（90 天）、已刪聊天文字與雙磁碟附件（30 天）已由 `privacy:prune-logs` 每日自動清除；剩餘學生個資去識別化（停課滿 2 年）預計於 2027-09 前實作（2026-11-17 試跑 0 人符合）。
4. **沒有「退班/退學」封存流程**——目前只有「硬刪除」或「不刪除」兩種選項，沒有中間的封存/去識別化選項。
5. **跨分校範圍靠慣例而非框架保證**——每個個資 endpoint 都需要個別稽核，沒有單一可信賴的隔離機制。
6. 一個正面先例：`2026_07_24_130000_require_verified_parent_line_bindings.php` 顯示團隊已經執行過一次真正的 P0 隱私圍堵修復（讓未驗證的家長 session 全域過期）——未來的保存/補救 migration 可以參考這個做法的寫法。

---
_本文件為唯讀程式碼盤點產出，非正式法遵稽核。對應 GitHub #889。後續動作（例如把公開 disk 改成受保護 disk、補齊刪除 cascade、建立保存期限排程）屬於實際程式碼變更，需依 `docs/governance/RISK_BASED_MERGE_POLICY.md` 分類風險等級後另開 PR，不在本文件範圍內直接執行。_
