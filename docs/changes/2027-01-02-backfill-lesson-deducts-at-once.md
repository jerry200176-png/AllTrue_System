## 2027-01-02 — fix(courses): 補登已上過的課，當場簽到並扣堂（#6997）
<!-- release-notes: silent_ship=silent-2027-01-02-backfill-lesson-deducts-at-once -->
<!-- silent-reason: the screen already showed the lesson as taught; the remaining count now matches it, no new button or wording to learn -->

- 主任用「補課／補登」記一堂已經上過的課時，原本只把課堂標成已上，沒有簽到也沒有扣堂，要等評量核准；現在當場簽到並扣堂，剩餘堂數立刻少 1，老師薪資只算 1 次。
- 評量仍維持待填，核准時因已扣過不會重複扣。老師自己送出的補登仍等主任處理，不自動扣。
- 共用方案堂數已用完、或課堂是請假／取消／試聽時，照原本規則不扣，訊息仍是「待老師填寫評量」。
- 沒有 migration。已存在的 17 堂未扣堂資料不在這次，需另行預覽後逐堂更正。
- 驗證：`AddSessionConflictTest`（預設補登會扣堂且評量待填；之後核准不重複扣）。
