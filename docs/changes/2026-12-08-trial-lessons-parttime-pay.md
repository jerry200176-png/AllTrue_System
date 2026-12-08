## 2026-12-08 — feat(payroll): 試聽課算進兼職老師薪資（in-app #633、#646）
<!-- release-notes: staff_update=staff-2026-12-08-trial-lessons-parttime-pay -->

- Founder 2026-12-08（選項 1「要算」）：兼職薪資不再排除 `ClassType=trial`。試聽課有有效到班點名就進薪資，時薪沿用同年級一般課（`payroll.base_rates`）。試聽暫留不是堂次，轉成正式試聽並點名後才計薪。
- 點名狀態「試聽有到」（`trial`）改為計薪、仍不扣堂（`AttendanceStatus` payable=true），和以到班／遲到點名的試聽課一致。
- 同步：異常檢查與「已結束未點名」清單也包含試聽課，未點名的試聽課會提醒，不會算進薪資。
- 已鎖帳月份讀快照，不受影響；未鎖帳月份重新計算時會加入試聽課。
