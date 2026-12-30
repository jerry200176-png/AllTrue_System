# 新增課程：錯誤回饋寫在表單上（#6884 §8.6 第 ② 步：C7、C8、O6）

從「課程查找 → 新增課程」打開，什麼都不填就按送出；再切到「多科共用方案」。預覽版假資料（`frontend/preview/`），沒有真實學生或家長資料。

改之前按送出會跳瀏覽器原生視窗「請選擇學生」（一次只說一格；原生視窗截不到圖，所以「改之前」的圖看起來沒有任何提示），關掉再按才說「請選擇老師」。

| 畫面 | 寬度 | 改之前 | 改之後 |
| --- | --- | --- | --- |
| 沒填必填就送出・表單上半（沒填的欄位標紅） | 1280 | [改之前](before-1280-missing-top.png) | [改之後](after-1280-missing-top.png) |
| 沒填必填就送出・表單上半 | 390 | [改之前](before-390-missing-top.png) | [改之後](after-390-missing-top.png) |
| 沒填必填就送出・按鈕上方（一次列出缺哪幾格） | 1280 | [改之前](before-1280-missing-bottom.png) | [改之後](after-1280-missing-bottom.png) |
| 沒填必填就送出・按鈕上方 | 390 | [改之前](before-390-missing-bottom.png) | [改之後](after-390-missing-bottom.png) |
| 多科共用方案・送出鈕不能按的原因寫在鈕旁邊 | 1280 | [改之前](before-1280-package-blocked.png) | [改之後](after-1280-package-blocked.png) |
| 多科共用方案・送出鈕不能按的原因 | 390 | [改之前](before-390-package-blocked.png) | [改之後](after-390-package-blocked.png) |

欄位、預設值、金額試算、檢查規則與送出的資料都沒有變；只有「怎麼告訴主任」變了。

## 逐科漏填與確認操作

以下在隔離的「課程查找」頁使用 Chromium 390 × 844 實測。資料及請求均由本機測試替身提供。比較基準為本 PR 的 `3d737d45b`。

| 情境 | 補強前 | 補強後 |
| --- | --- | --- |
| 已填學生與方案名稱，兩科都漏填老師與開始日期 | [四格都沒有標記](before-390-subject-fields.png) | [兩科各標出兩格](after-390-subject-fields.png) |
| 同一次送出的按鈕上方 | [只說第一科老師](before-390-subject-issues.png) | [一次列出四格](after-390-subject-issues.png) |

模擬今天為 2026-12-30，開課日為 2027-01-14。點 1 月 5 日會顯示[預排的提醒](after-390-date-prompt.png)。按取消後日期仍未選，重新操作並確定後顯示[手動預排](after-390-date-accepted.png)。今天已過下課時間的補登另以元件測試驗證。

兩科選相同科目時，按「繼續建立」只送出一次模擬請求。全程沒有原生瀏覽器對話框，也沒有建立實際課程。
