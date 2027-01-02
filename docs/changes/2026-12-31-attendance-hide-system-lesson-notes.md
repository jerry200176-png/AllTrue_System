## 2026-12-31 — 出勤頁「今日已標記狀態堂次」不再顯示系統內部備註
<!-- release-notes: staff_update=staff-2026-12-31-attendance-hide-system-lesson-notes -->
- 這一區每一列下方原本會把堂次備註整段印出來，連系統自己寫的英文標記也一起出現（in-app #705，#6934）。
- 現在只顯示人寫的備註；備註同時有系統標記和人寫內容時只留人寫的部分，整段都是系統標記就不顯示。
- 判斷規則和課程管理頁共用同一份（`frontend/src/lib/sessionNoteDisplay.js`），課程管理頁顯示不變。
