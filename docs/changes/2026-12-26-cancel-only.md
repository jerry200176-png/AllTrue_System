## 2026-12-26 — fix(scheduling): 取消一堂課就只是取消，不再自動補一堂；請假才順延（#6686，in-app #691）
<!-- release-notes: staff_update=staff-2026-12-26-cancel-only -->

- 主任取消一堂課（`PATCH class-sessions/{id}`，狀態改成 cancelled）不再在最後補一堂。以前會補，主任再取消又補，沒有止境。請假的順延不變。
- 之後也不會長回來：由人取消的課，在取消的稽核列加記號（`source = released`），和「未上課」的記號（#6627）分開。`LessonNotHeld::flag()` 一次回答兩種記號，所以老師點名頁、每晚自動排課、共用方案的預算都不會再補這一堂。
- 行事曆和課程查找畫的「預排」（還沒有實際堂次的課）讀同一個記號，取消後不會再畫出一堂替補的課。標記「未上課」的課也一樣。
- 沒有記號的舊取消、系統自己取消的課，照舊會補。沒有 migration，不回頭改資料。
- 不加記號的兩種情況：取消的是請假那一堂（補的課已經在後面）；取消後沒有空缺（多排或重複的那一堂），否則續課時會少排一堂。
- 主任用「補排」或「逐堂手動排課」加回來都算。用「補排」時，會真的多一堂；以前會把最後一堂搬過來。加回來之後，這個記號就不再佔堂數，續課會照買的堂數排滿。加課的當下就在那筆取消的記號上寫明是哪一堂補上的（`rebooked_by`），之後只讀這個欄位，不再比對備註文字；補上的那一堂又取消時，記號回到原本那一堂，只留一堂。團班同一時段不論幾科都算一堂。「復原已取消」照常可用。
- 取消的訊息改成中文，不再出現 cancelled，也不再說會補課。堂數與金額的算法不變。
- 已知限制：「取消補課」（`ScheduleController::cancelExtraSchedule`，#6687 修改中）還沒有記號，照舊。共用方案加回來的課如果剛好排在固定時段，之後按「平均排課」會被重排，這時會少排一堂，畫面會說明，需要時再手動加。
- 驗證：`CancelOnlyReleasesLessonTest`，以及改成新規則的 `LessonNotHeldTest`、`CancelUsedUpContractLessonTest`、`LeaveCascadeSingleAuthorityTest`、`LeaveSuccessorShiftTest`。
