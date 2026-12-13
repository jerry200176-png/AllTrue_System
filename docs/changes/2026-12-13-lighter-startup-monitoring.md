## 2026-12-13 — 首頁只載入使用中的錯誤監測功能（#6195）
<!-- release-notes: silent_ship=silent-2026-12-13-lighter-startup-monitoring -->
<!-- silent-reason: 入口減少未使用的程式碼。家長與員工的畫面、操作和錯誤回報方式不變。 -->

- 只傳遞診斷回報會用到的方法，讓建置工具排除其餘未引用的程式。維持原有的載入時機與回報範圍。
