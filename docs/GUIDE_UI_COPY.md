# AllTrue UI 文案規範（去模板感 / 白話優先）

> **單一真相來源。** 所有面向主任/老師/家長的 UI 文字一律照本文件生成。  
> 適用範圍：頁面標題、空狀態、loading、錯誤訊息、按鈕文字、placeholder、說明文字。  
> 對齊：[`docs/RULE_DESIGN_SYSTEM.md`](RULE_DESIGN_SYSTEM.md)（視覺）、[`CHAT_BUG_SYSTEM.md` §3.8](CHAT_BUG_SYSTEM.md)（公開留言）

---

## 1. 語氣原則

AllTrue 是補習班**營運後台**，不是消費者 App 或行銷頁：

| 要 | 不要 |
|---|---|
| 簡短、能掃 | 長段「溫馨提示」 |
| 動詞開頭（建立/確認/查看）| 名詞 + 說明（「關於…」）|
| 說得出「下一步」 | 單純陳述現狀 |
| 繁體中文為主 | 夾雜英文 UI 字串 |
| 具體範例（`例：大安國中`）| 空泛 placeholder（`請輸入`）|

**家長看的畫面（Founder 2026-11-07）**：稱「您」；不用責怪的字（欠／逾期／未繳 → 待繳／已過繳費日）；出錯時說「還沒…，請再試一次」，不說「失敗／無效／不可」。行政畫面照原本用語。

---

## 2. 空狀態公式

**公式：`[情境說明] + [下一步行動]`**

| 情境 | ❌ 舊寫法 | ✅ 新寫法 |
|---|---|---|
| 學生無課程 | 無資料 | 尚無課程記錄。請至學生管理建立課程。 |
| 本日無排課 | — | 今日沒有排課。可至智慧行事曆新增。 |
| 待審評量為零 | 無待審項目 | 目前沒有等待審核的評量。 |
| 搜尋無結果 | 無結果 | 找不到符合「`{{ keyword }}`」的結果。請調整搜尋條件。 |
| 歷史記錄空白 | — | 尚無操作記錄。 |

Empty state 元件：用 `AtEmpty`（#688），圖示用 `material-symbols-outlined`，**禁止 emoji**。

---

## 3. Loading 狀態

全站統一：

```
載入中…
```

- **全形省略號**（`…`），非英文 `...`
- 不加「請稍候」、不加 spinner 自訂色（用 `--ds-primary`）
- 骨架屏（skeleton）優先於整頁 spinner

---

## 4. 錯誤訊息

**公式：`[發生什麼] + [可以做什麼]`**

| 情境 | ❌ | ✅ |
|---|---|---|
| 儲存失敗 | Error 500 | 儲存失敗，請稍後再試。若問題持續，請聯絡管理員。 |
| 表單驗證 | invalid input | 請填入學生姓名。 |
| 權限不足 | 403 Forbidden | 您沒有執行此操作的權限。 |
| 網路逾時 | Request timeout | 網路連線逾時，請確認網路後重試。 |

**拒絕訊息（後端回 422／409）**：`{ code, message }`，`message` 用同一個公式，並說「沒有登記任何款項」這類**沒有發生什麼**，讓人放心重試。
- ✅ 「7/3 的課在合約開始日（7/10）之前，不在任何帳單的日期內，所以這裡不能登記。請先看第一張帳單的金額是否已含這幾堂……沒有登記任何款項。」
- 同一句話也用在讀取時的「被擋原因」（`RULE_DESIGN_SYSTEM.md` §6.1），不要在前端另寫一份。
- 只寫真的可行的下一步；畫面名稱、按鈕名稱要和畫面上一字不差（例：「帳務中心」「改成不收」）。

**禁止**：
- `Oops`、`Something went wrong`、`Unexpected error`（英文 UI 字串）
- 直接暴露欄位名（`rate_unit`）、Controller 路徑（`XxxController::method`）、SQL
- 技術細節寫進 **internal note**，公開留言只寫白話

---

## 5. Placeholder 規範

| 欄位類型 | 格式 | 例子 |
|---|---|---|
| 姓名 | `請輸入全名` 或空白 | — |
| 學校 | `例：大安國中` | 具體範例勝過說明 |
| 電話 | `09xxxxxxxx` | — |
| 金額 | `0` 或空白（不寫「請輸入金額」）| — |
| 備註/自由文字 | 說明可填什麼 | `特殊需求、過敏、家長偏好等…` |

---

## 6. 按鈕文字

| 情境 | 文字 | 層級 |
|---|---|---|
| 主要行動 | `建立課程` / `儲存` / `確認` | Primary（一區塊一顆）|
| 取消/退出 | `取消` | Ghost |
| 刪除/危險 | `刪除` / `移除` | Danger |
| 匯出 | `匯出 Excel` | Secondary |
| 審核通過 | `核准` | Primary |
| 審核退回 | `退回` | Secondary 或 Danger（擇一，全站統一）|

**禁止**：`OK`、`Submit`、`Confirm` 等英文按鈕（除 Login 頁刻意英文外）。

---

## 7. 說明文字長度

- **卡片/列表 tooltip**：1 句以內
- **表單 hint**：≤ 2 句
- **Modal 說明**：≤ 3 句，超過改用 `AtEmpty` 下一步 + 連結說明文件
- **導覽步驟（pageGuideConfig）**：description ≤ 2 句；詳細說明放 Help Guide

---

## 8. 禁止清單

- 裝飾性 emoji（`🎯`、`✨`、`💡`）當 UI 文案或狀態圖示
- 「溫馨提示：」前置詞
- 英文 UI 字串（`No data`、`Loading...`、`Please fill in`）
- 同義重複（「確定要刪除嗎？此操作不可還原，刪除後資料將永久消失」→「確定刪除？此操作無法復原。」）

---

## 9. 首批需改熱點（Wave 2 順便修）

| 檔案 | 問題 | 建議 |
|---|---|---|
| `StudentsList.vue` | textarea `placeholder="特殊需求、過敏、家長偏好等..."` | 改全形省略號 `…` |
| 各頁 `.empty-text` | 只寫「無資料」無下一步 | 套用第 2 節公式 |
| `BugReportsPage.vue` | 若有機器人語氣說明 | 改為「回報問題」簡短說明 |
| `pageGuideConfig.js` | description 超過 2 句 | 截短；詳細放 Help Guide |

---

## 10. 帳務用語（主任／行政畫面）

對齊 Stripe／Filament：狀態與文件用**人話標籤**，不把內部表名、英文模型名、斜線工程詞塞進畫面。

| 內部概念 | 畫面用語 | 不要寫 |
|---|---|---|
| Invoice | 帳單 | Invoice、INV 當標題 |
| Payment | 收款／收款紀錄 | Payment、付款流水 |
| Receipt / PaymentReport | 收據 | Receipt、核帳紀錄當主詞 |
| applied | 已記入 | 已套用（會計黑話） |
| void / credit | 撤銷收款／更正收款 | 沖銷、負值沖銷 |
| overpaid | 多收待處理 | 溢收/待沖銷 |
| AR Ledger | 學生帳務 | AR Ledger |

**斜線規則**：一欄一個意思。用「帳單（科目）」或兩個欄位，不要「帳單 / 課程」「查看 / PNG」。

**帳務中心說明句**：說「統計方式不同」，不要寫「口徑」「同源查核」。

**掃讀密度（Filament／Carbon）**：對帳主表只放帳單＋金額＋狀態；收款用展開時間線。摘要用緊湊列，不要五張大卡搶首屏。異常先顯示需處理項，其餘收合。勾選後批次操作列 sticky，不要用說明句教使用者去找按鈕。

**編號顯示**：畫面上 `INV-`／`RCPT-`／`PAY-`／`LEGACY` 用 `humanizeDocumentRef` 轉成「帳單-／收據-／收款-／舊資料」。API 仍可保留機器碼。

**API 錯誤**：`Forbidden`、`*_id required` 等英文 payload 經 `humanizeApiErrorMessage` 再顯示；後端新錯誤訊息直接寫繁中。

---

## 參考

- Stripe Dashboard microcopy（短句、動詞開頭、不寫「點擊」）
- GitHub Primer content guidelines（empty state 公式）
- Filament table `label()`／badge 狀態色（人話標籤，不暴露模型名）
- Epic #687、`docs/RULE_DESIGN_SYSTEM.md`
