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
