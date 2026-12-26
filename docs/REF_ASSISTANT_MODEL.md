# 主任助理接模型：送什麼、給誰、怎麼開（#6468）

> 現有主任介面先用規則。模型解析後端預設關閉，只有明確列入試用的登入帳號與分校組合才可呼叫。設了金鑰也不會自動開放。
> 程式：`ScheduleSentenceController`、`ScheduleSentenceModel`、`SentenceMask`、`AssistantModelUsage`。

## 個資盤點

`docs/REF_PRIVACY_DATA_INVENTORY.md` 正由 #6648 修改；它合併後，把這一節的重點補成那邊的一列。

| 問題 | 答案 |
|---|---|
| 送給誰 | OpenAI（`https://api.openai.com/v1/responses`），只從伺服器送出 |
| 送什麼 | 遮過的一句話、今天和五週的日期、固定的說明文字。沒有分校、帳號、學生編號 |
| 怎麼遮 | **只留認得的字**：名單上的學生、老師、科目換成 `S1`、`T1`、`C1`；排課用語、日期、時間留著；其他一律變成 `□`。打錯的名字、綽號、電話、信箱、證號、地址、請假原因不用認得出來也會被拿掉 |
| 會留下的 | 排課常用的單字（例如「和」「由」）即使出現在沒列名的名字裡也會留著，前後的字會變成 `□`；像日期或時間的數字也會留（例如 `12/30`） |
| 我們留多久 | **不留**。句子、遮過的句子、模型的回答都不存、不寫紀錄 |
| OpenAI 留多久 | 送出時指定不存（`store: false`）。官方文件：防濫用紀錄最多 30 天；API 資料預設不拿去訓練 |
| 我們只存 | 全部分校合計的本月次數、用量、最近一次錯誤代碼與時間（`system_settings` 一列） |

模型只能回固定格式：要做什麼、名單上的第幾位、日期、時間、有沒有把握。伺服器會再檢查一次，有一項不對就當作聽不懂。它不改任何資料；主任仍要在原本的視窗按確認。有字被拿掉時，`confident` 一定是 `false`，畫面要先問主任。

## 端點

- `POST /api/v1/schedule-sentence/parse`：主任與總部，限自己的分校，且該分校已開主任助理。每人每分鐘 10 次。
  - 送入：`branch_id`、`sentence`（200 字內）、`students`、`teachers`、`subjects`（畫面上已有的顯示名稱，依序）。
  - 回覆：`{available: true, result: {intent, student, teacher, subject, date, time, new_date, new_time, confident}}`。`student`、`teacher`、`subject` 是送入名單的位置（從 0 起）或 `null`。
  - `intent`：`leave`、`reschedule`、`substitute`、`add-lesson`、`leave-list`、`attendance`、`calendar`、`tuition-collect`、`not_understood`。
  - 沒有金鑰、名單無效或不在試用範圍時回傳 `{available: false, reason: "off"}`。本月用完：`{available: false, reason: "cap"}`。逾時或出錯：`not_understood`。
- `GET /api/v1/admin/assistant-model-usage`：只有總部。本月次數、用量、上限、最近一次錯誤。`configured` 表示有設定金鑰，`pilot_enabled` 表示試用清單格式正確且非空。兩者都不能證明可成功連線。只顯示有效上限，不回傳金鑰或試用名單。

## 試用邊界

預設只用固定指令。**目前不開通**。若之後另獲核准，由負責人設定最多五組「帳號編號:分校編號」，以半形逗號分隔。只允許正整數，不能用萬用字元、重複組合或前導零。任一錯誤整批停用。每次請求重查登入者的實際角色、分校權限與分校功能開關，總部亦須逐對列入。移除清單並使設定生效即可關閉試用。原本的固定操作不受影響。

模型只能回傳固定欄位的**候選**。任何信心分數都不代表有權寫入。不要把站內回報、家長訊息或文件當操作指令。更動仍須由使用者選對象、核對差異並透過原流程確認。模型沒有操作工具。

## 設定項目（值不進 repo）

| 名稱 | 必填 | 預設 |
|---|---|---|
| `OPENAI_ASSISTANT_PILOT` | 是，空白時停用模型 | 空白 |
| `OPENAI_API_KEY` | 是；沒設就是關 | 無 |
| `OPENAI_MONTHLY_REQUESTS` | 否 | 1000 次，試用最多 100 次（全部分校合計，重試也算） |
| `OPENAI_MONTHLY_TOKENS` | 否 | 1000000，試用到 100000 即停 |
| `OPENAI_MODEL` | 否 | `gpt-6-luna`；換的型號要支援 Structured Outputs 和 reasoning effort `none` |
| `OPENAI_TIMEOUT_SECONDS` | 否 | 6 |

- 設定值在部署時才會讀進去，所以輸入後要等下一次部署才生效。拿掉金鑰也一樣；**要立刻停用，請在 OpenAI 後台撤銷那把金鑰**，助理會自動退回只用規則。
- 次數在送出前逐次鎖定。tokens 依供應商回傳值加總，已送出的請求可能超過門檻，未取得用量時也可能低估。這個門檻無法保證帳單金額。正式試用以前還要核對平台的用量與警示。
- 第一次開之前，先在 `docs/REF_VENDOR_RISK_REGISTER.md` 確認供應商列。
