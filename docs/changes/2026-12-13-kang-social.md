## 2026-12-13 — feat(curriculum): 教材範本加入五冊康軒社會目錄（#5329）
<!-- release-notes: staff_update=staff-2026-12-13-kang-social -->

- 七、八年級上下學期與九年級下學期共 79 課。主任從原目錄帶入即可編輯，單元名稱放在備註，保留各校自行設定段考範圍的方式。
- 取自[彰化縣 115 學年度課程計畫](https://www.curriculum.chc.edu.tw/years/115/schools)，七、八、九年級分別核對 9、5、14 校。每校每課一票，整冊各課都達八成才收錄。換頁時只採認符合既有過半數完整標題、同單元與同課次的延續列。九年級上學期歷史第一課只有 11 校同名，這冊仍由主任自訂。
- 維護時可執行 <code>python3 scripts/exams/build_social_catalog.py --fetch</code> 核對。畫面與建置不連線到課程計畫平台。
