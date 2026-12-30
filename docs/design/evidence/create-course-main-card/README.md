# 新增課程主畫面：欄位順序與費用試算（#6884 §8.5，版面重整第一段）

從「課程查找 → 新增課程」打開。預覽版假資料（`frontend/preview/`），沒有真實學生或家長資料。設計稿與每一格的去處見 [`docs/design/create-course-layout-2026-12-30/`](../../create-course-layout-2026-12-30/README.md)（在分支 `docs/6884-create-course-layout-design`）。

| 畫面 | 寬度 | 改之前 | 改之後 |
| --- | --- | --- | --- |
| 表單上半（費用旁邊就是購買堂數，試算在正下方） | 1280 | [改之前](before-1280-top.png) | [改之後](after-1280-top.png) |
| 表單上半 | 390 | [改之前](before-390-top.png) | [改之後](after-390-top.png) |
| 表單最下面（試算與「開課日：…」資訊條不再在這裡） | 1280 | [改之前](before-1280-bottom.png) | [改之後](after-1280-bottom.png) |
| 表單最下面 | 390 | [改之前](before-390-bottom.png) | [改之後](after-390-bottom.png) |

「改之前」的圖是同一天稍早從 main 拍的；之後 main 只多合併了 #6885（課程設定改老師），沒有動到這張表單。
