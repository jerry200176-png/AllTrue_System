## 2027-01-02 — fix(line): 四校的「家長訊息」先關回去，等公告發出再開（#6440）
<!-- release-notes: silent_ship=silent-2027-01-02-parent-message-pilot-off -->
<!-- silent-reason: 各分校開關都關著，教職員畫面和以前一樣；選定分校並開放時再發版本更新卡 -->

- #6812 在家長公告發出、每晚清除確認之前就自動合併了。這裡拿掉新店、大安、木柵、興隆的開關和對應的版本更新卡，所有分校回到關閉。
- 保留 #6812 的兩處文字：總部「看不懂的在說什麼」標題寫明兩週合計，以及 `ParentIntent::unclear` 的註解。
- 開放時再加回選定分校的 `FEATURE_LINE_PARENT_MESSAGES_CAMPUS_<分校編號>`。驗證：`FeatureFlagCacheTest`。
