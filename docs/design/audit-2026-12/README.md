# 五個常用畫面的設計稽核（2026-12-28）

依據：私有庫 HB#286 工作四。只新增本資料夾，不改畫面程式、`design.md`、色票或檢查。

**現成的有哪些、接在哪裡、新增了什麼**：規範用 [`design.md`](../../../design.md) 指向的 [`RULE_DESIGN_SYSTEM.md`](../../RULE_DESIGN_SYSTEM.md)、[`PAGE_TEMPLATE.md`](../PAGE_TEMPLATE.md)、[`GUIDE_UI_COPY.md`](../../GUIDE_UI_COPY.md) 與 [`GUIDE_DESIGN_QA_SMOKE.md`](../../GUIDE_DESIGN_QA_SMOKE.md)，工具用負責人指定的六個。新增的只有這份稽核和對照圖，沒有另寫規則。

## 結論

- 最該先改：出缺勤的「確認」。老師沒選狀態就按，系統直接記成到班，而到班會扣堂。已在預覽版實際按過，送出的內容是 `Status: present`，送出前沒有任何提醒。
- 第二：學習評量預先選好「已完成」「良好」，家長看得到這兩項。
- 共通問題：手機最上面 139px（老師）到 193px（主任）是分校、帳號和圖示，橘色浮動按鈕又會蓋住「確認」。

## 為什麼選這五個

目前沒有使用次數，這是推論，等 HB#286 工作一的數據出來要再核對。

| 畫面 | 理由 |
|---|---|
| 教學工作台（老師） | 登入後第一頁，手機底部第一格 |
| 出缺勤（老師） | 老師和主任的手機底部都有，每堂課都要做 |
| 學習評量（老師） | 手機底部有，每堂課後都要填 |
| 今日工作台（主任） | 登入後第一頁，手機底部第一格 |
| 班級行事曆（主任） | 手機底部有；站內回報 690、691 都發生在這裡 |

依據是 `frontend/src/lib/navigationRegistry.js` 的手機底部選單，加上站內回報 686–692。686、688、689 是共用方案的堂數，在學生與課程畫面，屬於計算規則，不是版面。687、692 的內容只在正式系統，公開工單沒有寫，沒有拿來當依據。學生管理也在主任手機底部，是第六名。

## 對照圖

每張左邊是現在（預覽版、假資料、390×844），右邊是建議。三個問題的答案、拿掉的東西、按幾下都寫在圖上。GitHub 直接看圖，HTML 可下載後用瀏覽器開。

| 畫面 | 看圖 | 原始檔 | 主要工作：現在 → 建議 |
|---|---|---|---|
| 教學工作台 | [圖](mocks/1-teacher-home.webp) | [HTML](mocks/1-teacher-home.html) | 點完第一位學生 3 下 → 3 下；第一屏待辦 1／5 → 5／5 |
| 出缺勤 | [圖](mocks/2-attendance.webp) | [HTML](mocks/2-attendance.html) | 三堂到班一堂請假 6 下 → 4 下；第一屏 1／4 → 4／4 |
| 學習評量 | [圖](mocks/3-learning.webp) | [HTML](mocks/3-learning.html) | 打開一堂 1 下 → 1 下；寫第一格要捲 1.3 屏 → 不用捲 |
| 今日工作台 | [圖](mocks/4-director-home.webp) | [HTML](mocks/4-director-home.html) | 去點名 1 下加捲動 → 1 下 |
| 班級行事曆 | [圖](mocks/5-calendar.webp) | [HTML](mocks/5-calendar.html) | 打開一堂課 1 下加捲動 → 1 下；第一屏課堂 0／5 → 5／5 |

「6 下」是現在最快的走法：全選、取消一位、全部到班、請假、確認、再確認。「4 下」是全部到班、改一位請假、送出、確認。請假的再確認保留。建議圖的按幾下是照圖數的，還沒做成可以按的版本。

畫圖時退回自己的三個做法：拿掉首頁彩色圖示（那是已核准的樣子，放回）、行事曆漏了換日期（補回）、一列放兩個狀態標籤（規則是一個，改成一個標籤加一行字）。

## 原有功能放到哪裡

標「第一屏」的圖只畫打開後不捲動看到的部分。除了上面「拿掉了什麼」列的，其他功能全部保留。沒畫出來的，位置和做法照舊：

| 畫面 | 沒畫在第一屏、但保留的 |
|---|---|
| 教學工作台 | 待確認的請假（有才出現，接在「今天要完成」下面）、上班／下班打卡按鈕與確認、本週已上幾小時、連續使用天數、本週其他天和每堂的評量與回報、載入中與失敗提示 |
| 出缺勤 | 科目待核對、今日已標記的堂次、出缺勤紀錄與查詢、待補點名，都在往下捲的地方；請假、缺席送出前的確認照舊。主任的老師更正申請、點名摘要、手動登記、老師打卡、未識別刷卡不在這次建議範圍，不變 |
| 學習評量清單 | 本週檢視、未填與新留言篩選、進階篩選、近 90 天提示、完整評量，都在「填過的評量」；主任的審核與批次操作不變 |
| 學習評量填寫 | 上次約定驗收、卡在哪裡、這次怎麼補強、下次要驗收什麼、教材單元、本次作業、下次週考、上課狀況、家長溝通、家長回覆、主任評語、草稿、需修改說明。[圖的第三排](mocks/3-learning.webp)畫了往下捲的部分。授課老師寫在標題第二行 |
| 今日工作台 | 家長訊息、連接自己的 AI、摘要數字、課表正確度、完整營運分頁、助理的「用講的」、載入中與失敗提示 |
| 班級行事曆 | 教室、老師、學生篩選、老師請假、試聽暫留、排課備註、教室管理，都在篩選與更多；點空格排課、拖曳調課仍在格子裡 |
| 行事曆單堂視窗 | 取消確認、安全復原與原因、改到其他合約的欄位、取消補課、刪除此調課、衝堂警告、評量紀錄、家長留言；還沒開新版換老師的分校，「調課」和「換代課老師」分成兩項。[圖的第三排](mocks/5-calendar.webp)畫了這些情況。老師看到的「學習評量」按鈕照舊 |

實作時每一項都要逐一點過，條件式的動作用測試鎖住。

## 稽核結果

「違規」＝違反我們自己的規範，算錯誤。「改進」＝工具或實際操作發現，規範沒有寫到。每個畫面內，越上面的，拿手機的老師或主任越有感。路徑省略 `frontend/src/`。

### 每個畫面都有

| # | 問題 | 類別 | 規則或工具 | 位置 |
|---|---|---|---|---|
| 1 | 橘色浮動按鈕蓋住內容；出缺勤第一屏蓋掉「確認」的三分之一。主任右上角已有同一功能的入口 | 改進 | ui-ux-pro-max：Fixed Positioning | `components/BugReportLauncher.vue:848`、`App.vue:281` |
| 2 | 分校、帳號、圖示佔掉最上面 139–193px，頁面標題才開始 | 改進 | impeccable distill；frontend-design：Restraint | `App.vue:370`、`:505`、`:519` |
| 3 | 帳號寫「老師 Teacher」「主任 Director」 | 違規 | GUIDE_UI_COPY §8 英文字串 | `App.vue:2336` |

### 出缺勤

| # | 問題 | 類別 | 規則或工具 | 位置 |
|---|---|---|---|---|
| 4 | 沒選狀態按「確認」會記成到班 | 改進（最優先） | impeccable critique：Error Prevention | `pages/AttendancePage.vue:2183` |
| 5 | 每位學生一顆黑色「確認」，再加「開始點名」「補建並點名」，四堂課有六顆實心主按鈕；其中「今日待點名」一個區塊就有五顆 | 違規 | RULE §2 第 2 條：一個區塊只放一顆實心主按鈕（PAGE_TEMPLATE §2 管的是頁首、§5 第 7 條是每列一顆看得到的按鈕，都沒有要求每列用實心） | `pages/AttendancePage.vue:196`、`:432`、`:481` |
| 6 | 「先完成今日點名」整張卡，按鈕只是捲到下面 | 改進 | impeccable distill | `pages/AttendancePage.vue:187` |
| 7 | 用說明小字解釋哪些會扣堂 | 違規 | RULE §7 不用說明文字修看不懂 | `pages/AttendancePage.vue:259` |
| 8 | 卡片裡再放有框的卡片 | 違規 | PAGE_TEMPLATE §4 | `pages/AttendancePage.vue:385` |
| 9 | 「全選」勾選框 13px，規定 20px | 違規 | PAGE_TEMPLATE §5 第 5 條 | `pages/AttendancePage.vue:294` |
| 10 | 錯誤訊息寫死 13px，不跟字級設定 | 違規 | PAGE_TEMPLATE §6 | `pages/AttendancePage.vue:226`、`:3266` |
| 11 | 仍用舊圖示字型 | 違規 | RULE §6.1 第 5 條，只用 lucide | `pages/AttendancePage.vue:478`、`:491` |

### 學習評量

| # | 問題 | 類別 | 規則或工具 | 位置 |
|---|---|---|---|---|
| 12 | 「已完成」「良好」預先選好，家長看得到 | 改進（優先） | impeccable critique：Error Prevention | `pages/LearningRecordsPage.vue:2668`、`:2673`；`components/parent/ParentLearningRecordsCard.vue:48` |
| 13 | 填寫視窗前六格都不能改，第一個能寫的在 804px 深 | 改進 | frontend-design：Restraint | `pages/LearningRecordsPage.vue:1073` |
| 14 | 清單上面疊了兩列按鈕、兩列篩選，第一屏只剩一堂課 | 違規 | PAGE_TEMPLATE §8 清單頁先給清單，篩選一列 | `pages/LearningRecordsPage.vue:8`、`:58`、`:217` |
| 15 | 「從課表填寫」和每一堂的「填評量」都是黑色主按鈕，課表一個區塊就有四顆 | 違規 | RULE §2 第 2 條 | `pages/LearningRecordsPage.vue:25`、`components/learning-records/LearningScheduleLesson.vue:37` |
| 16 | 頁面左邊只留 10px，其他頁是 16px | 違規 | PAGE_TEMPLATE §1 | `pages/LearningRecordsPage.vue:2` |
| 17 | 填寫視窗寫死 12、13、15px，並用舊圖示字型 | 違規 | PAGE_TEMPLATE §6；RULE §6.1 第 5 條 | `pages/LearningRecordsPage.vue:1116`、`:1141` |
| 18 | 不能改的欄位還標紅色必填星號 | 改進 | web-design-guidelines：Forms | `pages/LearningRecordsPage.vue:1076` |
| 19 | 欄位提示用「...」，不是「…」 | 違規 | GUIDE_UI_COPY §5、§9 | `pages/LearningRecordsPage.vue:1237`、`:1244`、`:1258` |

### 教學工作台

| # | 問題 | 類別 | 規則或工具 | 位置 |
|---|---|---|---|---|
| 20 | 同一堂課拆成「待點名」「待填評量」兩筆，兩位學生就排了四張 | 改進 | impeccable distill | `pages/TeacherHomePage.vue:56`、`:101` |
| 21 | 用一句說明加一整段「排序規則」解釋順序 | 違規 | RULE §7 | `pages/TeacherHomePage.vue:30`、`:78` |
| 22 | 狐狸卡把今日任務再說一次，標題上還有小標，字 12–13px | 違規 | PAGE_TEMPLATE §2 標題上不放標籤、§6 字級 | `pages/TeacherHomePage.vue:206`、`:1393` |
| 23 | 卡片裡再放黃底有框的卡片 | 違規 | PAGE_TEMPLATE §4 | `pages/TeacherHomePage.vue:56` |
| 24 | 今天的事還寫兩次 `2026-12-28` | 改進 | taste-skill；impeccable clarify | `pages/TeacherHomePage.vue:70`、`:71` |
| 25 | 裝飾用的 ✦ 和舊圖示字型 | 違規 | GUIDE_UI_COPY §8；RULE §6.1 第 5 條 | `pages/TeacherHomePage.vue:62`、`:223` |

### 今日工作台

| # | 問題 | 類別 | 規則或工具 | 位置 |
|---|---|---|---|---|
| 26 | 第一屏是助理和字級，「去點名」和待辦都要捲才看得到 | 違規 | DESIGN_QA_SMOKE：第一個可操作區是今日待辦 | `pages/DirectorDashboard.vue:39`、`:86` |
| 27 | 待點名出現兩次：上面的卡、下面的清單 | 違規 | DESIGN_QA_SMOKE：每個決策類型只出現一次 | `pages/DirectorDashboard.vue:60`、`lib/directorDashboardTasks.js:144` |
| 28 | 「查看為什麼這些工作排在前面」用小字解釋排序 | 違規 | RULE §7 | `pages/DirectorDashboard.vue:134` |
| 29 | 字級三選一放在首頁，帳號選單裡已經有 | 改進 | impeccable distill | `pages/DirectorDashboard.vue:24`、`App.vue:438` |
| 30 | 頁面標題是 `h1`，規定 `h2` | 違規 | PAGE_TEMPLATE §2 | `pages/DirectorDashboard.vue:17` |

### 班級行事曆

| # | 問題 | 類別 | 規則或工具 | 位置 |
|---|---|---|---|---|
| 31 | 第一屏一堂課都看不到，最早一堂在 835px 深 | 違規 | PAGE_TEMPLATE §8 第一屏只給一件事 | `pages/SmartCalendar.vue:9`、`:62`、`:201` |
| 32 | 手機寬 390，格子寬 506，右邊的老師要橫捲才知道有課 | 改進 | ui-ux-pro-max：Table Handling | `pages/SmartCalendar.vue:3934` |
| 33 | 狀態用「✓ ! ○ 假 評」，要查圖例才懂 | 違規 | RULE §6.1 第 3 條，狀態要有文字 | `lib/lessonStatusBadge.js:8` |
| 34 | 字小到 8、9px，不跟字級設定 | 違規 | PAGE_TEMPLATE §6 | `pages/SmartCalendar.vue:3748`、`:3758`、`:3961` |
| 35 | 老師色塊 28px、老師篩選 31px 高，手指不好按 | 違規 | PAGE_TEMPLATE §8 至少 44px | `components/calendar/TeacherColumnHeader.vue:5`、`components/calendar/WeekTeacherChips.vue:63` |
| 36 | 按鈕用 📋 🚫 ↪ 當圖示 | 違規 | GUIDE_UI_COPY §8；RULE §6.1 第 5 條 | `components/calendar/modals/CalendarSessionEditModal.vue:70`、`:86`、`:92` |
| 37 | 同一組按鈕有橘、綠、紅、灰外框，看不出哪個重要 | 違規 | RULE §7 不超過兩個強調色 | `components/calendar/modals/CalendarSessionEditModal.vue:520`、`:522`、`:530` |
| 38 | 「排課處理流程」整條教學，加上單堂視窗兩段說明 | 違規 | RULE §7 | `pages/SmartCalendar.vue:39`、`components/calendar/modals/CalendarSessionEditModal.vue:54`、`:142` |
| 39 | 頁面左邊只留 10px | 違規 | PAGE_TEMPLATE §1 | `pages/SmartCalendar.vue:2` |

共 39 項：違規 28 項，改進 11 項。

## 規範本身的缺口（只是提案，沒有改）

1. 會扣堂、收錢或送給家長的動作，沒選就不能送出，也不能預先替人選好。現在沒有這條，所以 4 和 12 只能算改進。
2. 浮動按鈕不能蓋住可以按的東西；同一頁上方已有入口就不再浮一顆。
3. 手機最上面的共用區有高度上限，建議 64px。
4. 要填的表單，第一屏一定要看到第一個能寫的欄位；帶入的資料寫在標題。
5. 按鈕如果只是捲到同一頁的下面，就不要放。
6. 手機行事曆要寫明預設樣子、最小字級、狀態一律用字。
7. RULE §6 的狀態色與按鈕表仍有舊元件的橘色主按鈕，和 §0 的黑色主按鈕並存，讀的人要自己判斷，建議移到舊元件專用的一節。

## 怎麼做的、限制

- 工具只讀規則，沒有跑安裝程式或掛勾，也沒有加進庫。版本：taste-skill `033b4aa6`、ui-ux-pro-max `336a501b`、impeccable `4216d6b1`、make-interfaces-feel-better `9aa32c09`、frontend-design（anthropics/skills）`719bc4d7`、web-design-guidelines（vercel-labs/web-interface-guidelines）`434b7f91`。六個都找到了。
- make-interfaces-feel-better 的觸控尺寸和等寬數字，我們的規範已經有，所以歸在自家規則。taste-skill 主要給宣傳頁用，只採用刪除重複資訊這一點。frontend-design 要求大膽的新風格，和已核准的樣子衝突，沒有採用。
- impeccable 的自動掃描要下載執行檔，這次沒跑；引用的是人工對照它的規則。
- 既有檢查 `lint:design` 和 `check-ui-ratchet` 都通過：它們只擋變多，不擋已經存在的，所以上面的違規不會亮紅燈。
- 尺寸和按幾下是在預覽版用假資料量的（390×844、標準字級），沒有看正式資料，也沒有用真的手機。畫面上的「老師 #9002」和載入失敗的提示是假資料不全造成的，不算問題。
