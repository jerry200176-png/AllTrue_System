# AllTrue 教職員唯讀工具

> 由核准的讀取操作產生。從 backend 執行 `php artisan mcp:catalog > ../docs/REF_MCP_TOOLS.md` 更新。
> 加上 --json 可取得 MCP 契約。這是開發用目錄，實際可用工具由連線時的權限決定。

## 身分與分校 · whoami

查自己的角色與可見分校，含分校編號和名稱。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"type":"object","properties":{},"additionalProperties":false},"outputSchema":{"properties":{"role":{"type":"string"},"all_campuses":{"type":"boolean"},"campuses":{"items":{"additionalProperties":false,"properties":{"id":{"type":"integer"},"name":{"type":"string"}},"type":"object","required":["id","name"]},"type":"array"}},"type":"object","required":["role","all_campuses","campuses"]}}
```

</details>

## 操作說明查詢 · search_help

用完整問句或操作關鍵字查操作說明。依身分回傳問答庫的操作步驟或更新公告摘要，附標題和日期。查不到時可改用畫面或按鈕名稱，仍不確定請先澄清。無法查即時狀態或代操作。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"query":{"description":"操作關鍵字或中文問句，例如「各科輪流排」「預排課會算進點名進度嗎？」","minLength":1,"maxLength":100,"type":"string"},"limit":{"default":5,"minimum":1,"maximum":10,"type":"integer"}},"type":"object","required":["query"],"additionalProperties":false},"outputSchema":{"properties":{"results":{"maxItems":10,"items":{"additionalProperties":false,"properties":{"title":{"type":"string"},"date":{"type":"string"},"text":{"maxLength":300,"type":"string"}},"type":"object","required":["title","date","text"]},"type":"array"}},"type":"object","required":["results"]}}
```

</details>

## 我的回報進度 · my_reports

查本人近期回報與最後回覆時間，保留未讀。has_more 表示只列部分。logged_not_done 表示已記錄還沒做，resolved 待驗收，closed 結案未必修好。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"limit":{"default":10,"minimum":1,"maximum":20,"type":"integer"}},"type":"object","additionalProperties":false},"outputSchema":{"properties":{"has_more":{"type":"boolean"},"reports":{"maxItems":20,"items":{"additionalProperties":false,"properties":{"id":{"type":"integer"},"status":{"type":"string"},"logged_not_done":{"type":"boolean"},"created_at":{"type":["string","null"]},"updated_at":{"type":["string","null"]},"last_staff_reply_at":{"type":["string","null"]}},"type":"object","required":["id","status","logged_not_done","created_at","updated_at","last_staff_reply_at"]},"type":"array"}},"type":"object","required":["has_more","reports"]}}
```

</details>

## 今日點名摘要 · director_day

查台北今天授課分校的點名與預排，先用 whoami 確認單一分校。待點名含尚未開課及已結束待補登，不能相加。已處理含請假和缺席。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"date":{"description":"台北日期","type":"string"},"roll_call_total":{"description":"正式點名母數，等於待點名加已處理","minimum":0,"type":"integer"},"pending":{"description":"待點名，含尚未上課和已結束待補登的堂次","minimum":0,"type":"integer"},"settled":{"description":"已處理，含請假及缺席，不能當成出席人數","minimum":0,"type":"integer"},"projected":{"description":"預排待核對，不列入正式點名","minimum":0,"type":"integer"},"leave_requested":{"description":"請假申請中的堂次","minimum":0,"type":"integer"},"rescheduled":{"description":"已改期","minimum":0,"type":"integer"},"suspended":{"description":"停課","minimum":0,"type":"integer"},"ended_unmarked":{"description":"當日已結束仍待補登，已含在 pending，不可再加一次","minimum":0,"type":"integer"}},"type":"object","required":["branch_id","date","roll_call_total","pending","settled","projected","leave_requested","rescheduled","suspended","ended_unmarked"]}}
```

</details>

## 分校班務總覽 · director_briefing

查單一分校今日點名、未來 7 天排課覆蓋、未繳與待確認入帳筆數（和帳務中心相同）與優先待處理事項（含 AllTrue 直達連結，無學生個資）。先用 whoami 確認分校編號。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"date":{"description":"台北日期","type":"string"},"today_roll_call":{"additionalProperties":false,"properties":{"roll_call_total":{"minimum":0,"type":"integer"},"pending":{"minimum":0,"type":"integer"},"settled":{"minimum":0,"type":"integer"},"projected":{"minimum":0,"type":"integer"},"leave_requested":{"minimum":0,"type":"integer"},"rescheduled":{"minimum":0,"type":"integer"},"suspended":{"minimum":0,"type":"integer"},"ended_unmarked":{"minimum":0,"type":"integer"}},"type":"object","required":["roll_call_total","pending","settled","projected","leave_requested","rescheduled","suspended","ended_unmarked"]},"sessions_next_7d":{"description":"未來 7 天已排定堂數","minimum":0,"type":"integer"},"unpaid_active_courses":{"description":"僅供舊連線相容。與 unpaid_bills 相同，請只報一次未繳列數。","minimum":0,"type":"integer"},"billing_count_note":{"description":"早會回報未繳列數時的單位與舊欄位說明","type":"string"},"unpaid_bills":{"description":"還沒繳清的列數（同一門課好幾期欠款算一列），和「帳務中心」的「未繳」同一個數字；含還沒到期和已停課但還欠款的，不含要開帳單和需核對的","minimum":0,"type":"integer"},"awaiting_confirmation_bills":{"description":"家長已回報繳費、等主任確認的列數，和「帳務中心」的「待確認入帳」同一個數字；不含在未繳裡","minimum":0,"type":"integer"},"stranded_sessions":{"description":"還有剩餘但沒有排未來課的堂數（共用方案只算一次；沒有核對收款）","minimum":0,"type":"integer"},"trust_score":{"minimum":0,"maximum":100,"type":"integer"},"trust_status":{"type":"string"},"critical_count":{"minimum":0,"type":"integer"},"warning_count":{"minimum":0,"type":"integer"},"action_items":{"items":{"additionalProperties":false,"properties":{"key":{"type":"string"},"severity":{"type":"string"},"title":{"type":"string"},"next_step":{"type":"string"},"link":{"type":"string"}},"type":"object","required":["key","severity","title","next_step","link"]},"type":"array"},"links":{"additionalProperties":false,"properties":{"attendance":{"type":"string"},"calendar":{"type":"string"},"billing":{"type":"string"},"courses":{"type":"string"}},"type":"object","required":["attendance","calendar","billing","courses"]}},"type":"object","required":["branch_id","date","today_roll_call","sessions_next_7d","unpaid_bills","awaiting_confirmation_bills","stranded_sessions","trust_score","trust_status","critical_count","warning_count","action_items","links"]}}
```

</details>

## 老師排課空檔 · find_available_slots

查單一分校某日老師的可排課空檔與跨校忙碌容量，可指定老師姓名、時段與班型（老師姓名遮罩並附編號，無學生個資）。先用 whoami 確認分校編號。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"},"date":{"description":"欲查詢的台北日期，格式 YYYY-MM-DD","type":"string"},"teacher_name":{"description":"選填，老師姓名關鍵字","minLength":1,"maxLength":40,"type":"string"},"start_time":{"description":"選填，想確認的開始時間 HH:MM（需與 end_time 並用）","type":"string"},"end_time":{"description":"選填，想確認的結束時間 HH:MM（需與 start_time 並用）","type":"string"},"class_type":{"description":"班型：one_on_one、one_on_two、one_on_three 或 group","default":"one_on_one","enum":["one_on_one","one_on_two","one_on_three","group"],"type":"string"}},"type":"object","required":["branch_id","date"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"date":{"type":"string"},"class_type":{"type":"string"},"requested_window":{"type":["string","null"]},"truncated":{"type":"boolean"},"teachers":{"items":{"additionalProperties":false,"properties":{"teacher_id":{"type":"integer"},"teacher_name":{"type":"string"},"window_available":{"type":"boolean"},"free_windows":{"items":{"additionalProperties":false,"properties":{"start_time":{"type":"string"},"end_time":{"type":"string"}},"type":"object","required":["start_time","end_time"]},"type":"array"},"busy_slots":{"items":{"additionalProperties":false,"properties":{"start_time":{"type":"string"},"end_time":{"type":"string"},"same_campus":{"type":"boolean"},"class_type":{"type":"string"},"remaining_capacity":{"minimum":0,"type":"integer"}},"type":"object","required":["start_time","end_time","same_campus","class_type","remaining_capacity"]},"type":"array"}},"type":"object","required":["teacher_id","teacher_name","window_available","free_windows","busy_slots"]},"type":"array"},"calendar_link":{"type":"string"}},"type":"object","required":["branch_id","date","class_type","requested_window","truncated","teachers","calendar_link"]}}
```

</details>

## 學生現況快覽 · student_snapshot

查單一分校指定學生（姓名關鍵字或編號）的在學課程、剩餘堂數、近期排課、近期請假與帳務摘要。師生姓名遮罩並附編號，不含聯絡或銀行個資。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"},"student_name":{"description":"學生姓名關鍵字（與 student_id 至少擇一）","minLength":1,"maxLength":40,"type":"string"},"student_id":{"description":"學生編號（與 student_name 至少擇一）","minimum":1,"type":"integer"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"truncated":{"type":"boolean"},"students":{"items":{"additionalProperties":false,"properties":{"student_id":{"type":"integer"},"masked_name":{"type":"string"},"active_courses":{"items":{"additionalProperties":false,"properties":{"course_id":{"type":"integer"},"subject_name":{"type":"string"},"teacher_name":{"type":"string"},"class_type":{"type":"string"},"schedule_mode":{"type":"string"},"remaining_sessions":{"minimum":0,"type":"integer"},"shared_plan_id":{"description":"共用方案編號。同編號的課程共用同一個剩餘堂數，不能相加","type":["integer","null"]},"paid_confirmed":{"type":"boolean"},"has_pending_payment_report":{"type":"boolean"}},"type":"object","required":["course_id","subject_name","teacher_name","class_type","schedule_mode","remaining_sessions","shared_plan_id","paid_confirmed","has_pending_payment_report"]},"type":"array"},"upcoming_sessions":{"items":{"additionalProperties":false,"properties":{"date":{"type":"string"},"start_time":{"type":"string"},"end_time":{"type":"string"},"status":{"type":"string"},"teacher_name":{"type":"string"}},"type":"object","required":["date","start_time","end_time","status","teacher_name"]},"type":"array"},"recent_leaves":{"items":{"additionalProperties":false,"properties":{"date":{"type":"string"},"start_time":{"type":"string"},"end_time":{"type":"string"},"status":{"type":"string"}},"type":"object","required":["date","start_time","end_time","status"]},"type":"array"},"billing_summary":{"additionalProperties":false,"properties":{"paid_invoices":{"minimum":0,"type":"integer"},"unpaid_invoices":{"minimum":0,"type":"integer"},"partial_invoices":{"minimum":0,"type":"integer"},"pending_payment_reports":{"minimum":0,"type":"integer"},"unpaid_amount":{"minimum":0,"type":"integer"}},"type":"object","required":["paid_invoices","unpaid_invoices","partial_invoices","pending_payment_reports","unpaid_amount"]}},"type":"object","required":["student_id","masked_name","active_courses","upcoming_sessions","recent_leaves","billing_summary"]},"type":"array"},"links":{"additionalProperties":false,"properties":{"students":{"type":"string"},"courses":{"type":"string"},"billing":{"type":"string"}},"type":"object","required":["students","courses","billing"]}},"type":"object","required":["branch_id","truncated","students","links"]}}
```

</details>

## 請假與待補課名單 · leave_and_makeup_list

查單一分校指定期間的請假申請、待老師回覆與待補課名單（師生姓名遮罩並附編號）。等主任處理的案件，連結會直接打開該案件，主任在畫面上選時段按確認才會排補課。先用 whoami 確認分校編號。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"},"from_date":{"description":"選填，起日 YYYY-MM-DD（預設前 7 天）","type":"string"},"to_date":{"description":"選填，迄日 YYYY-MM-DD（預設後 14 天）","type":"string"},"status":{"description":"篩選：all、leave_requested、teacher_pending 或 needs_makeup","default":"all","enum":["all","leave_requested","teacher_pending","needs_makeup"],"type":"string"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"from_date":{"type":"string"},"to_date":{"type":"string"},"counts":{"additionalProperties":false,"properties":{"leave_requested":{"minimum":0,"type":"integer"},"teacher_pending":{"minimum":0,"type":"integer"},"needs_makeup":{"minimum":0,"type":"integer"}},"type":"object","required":["leave_requested","teacher_pending","needs_makeup"]},"truncated":{"type":"boolean"},"items":{"items":{"additionalProperties":false,"properties":{"student_id":{"type":"integer"},"masked_name":{"type":"string"},"date":{"type":"string"},"start_time":{"type":"string"},"end_time":{"type":"string"},"teacher_name":{"type":"string"},"status":{"type":"string"},"workflow_status":{"type":["string","null"]},"category":{"type":"string"},"link":{"type":"string"}},"type":"object","required":["student_id","masked_name","date","start_time","end_time","teacher_name","status","workflow_status","category","link"]},"type":"array"},"links":{"additionalProperties":false,"properties":{"attendance":{"type":"string"},"calendar":{"type":"string"}},"type":"object","required":["attendance","calendar"]}},"type":"object","required":["branch_id","from_date","to_date","counts","truncated","items","links"]}}
```

</details>

## 分校帳務繳費狀態 · billing_status_lookup

查單一分校指定月份帳單的已確認入帳、已回報待對帳與未繳狀態（不含預估與作廢帳單，學生姓名固定遮罩，已回報待對帳不得視為已繳）。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"},"billing_period":{"description":"選填，帳期月份 YYYY-MM（預設本月）","type":"string"},"status":{"description":"篩選：all、paid（已確認入帳）、pending_reconciliation（已回報待對帳）或 unpaid（未繳）","default":"all","enum":["all","paid","pending_reconciliation","unpaid"],"type":"string"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"billing_period":{"type":"string"},"counts":{"additionalProperties":false,"properties":{"paid":{"minimum":0,"type":"integer"},"pending_reconciliation":{"minimum":0,"type":"integer"},"unpaid":{"minimum":0,"type":"integer"}},"type":"object","required":["paid","pending_reconciliation","unpaid"]},"totals":{"additionalProperties":false,"properties":{"total_amount":{"minimum":0,"type":"integer"},"paid_amount":{"minimum":0,"type":"integer"},"unpaid_amount":{"minimum":0,"type":"integer"}},"type":"object","required":["total_amount","paid_amount","unpaid_amount"]},"truncated":{"type":"boolean"},"items":{"items":{"additionalProperties":false,"properties":{"invoice_id":{"type":"integer"},"student_id":{"type":"integer"},"masked_name":{"type":"string"},"status":{"type":"string"},"total_amount":{"minimum":0,"type":"integer"},"paid_amount":{"minimum":0,"type":"integer"},"due_date":{"type":["string","null"]},"link":{"type":"string"}},"type":"object","required":["invoice_id","student_id","masked_name","status","total_amount","paid_amount","due_date","link"]},"type":"array"},"billing_link":{"type":"string"}},"type":"object","required":["branch_id","billing_period","counts","totals","truncated","items","billing_link"]}}
```

</details>

## 學生段考讀書規劃 · exam_study_plan

依單一分校指定學生的學籍學校與年級，查詢已登記的未來段考日期、考前實際可上堂數與學習計畫倒排進度（含複習堂保留與缺堂預警；缺學校、缺段考或無學習計畫時明確標示，不猜測考期也不改課）。師生姓名遮罩並附編號。先用 whoami 確認分校編號。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"},"student_name":{"description":"學生姓名關鍵字（與 student_id 至少擇一）","minLength":1,"maxLength":40,"type":"string"},"student_id":{"description":"學生編號（與 student_name 至少擇一）","minimum":1,"type":"integer"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"as_of_date":{"type":"string"},"truncated":{"type":"boolean"},"students":{"items":{"additionalProperties":false,"properties":{"student_id":{"type":"integer"},"masked_name":{"type":"string"},"grade_id":{"type":["integer","null"]},"school_registered":{"type":"boolean"},"school_catalogued":{"type":"boolean"},"school_name":{"description":"僅在學校名稱屬於對照表內公認校名時回傳，避免自由文字外洩","type":["string","null"]},"missing_requirements":{"items":{"type":"string"},"type":"array"},"next_exam_date":{"type":["string","null"]},"next_exam_label":{"type":["string","null"]},"next_exam_days_left":{"type":["integer","null"]},"upcoming_exams":{"items":{"additionalProperties":false,"properties":{"academic_year":{"type":"integer"},"semester":{"type":"integer"},"sequence":{"type":"integer"},"label":{"type":"string"},"start_date":{"type":"string"},"end_date":{"type":"string"},"days_left":{"minimum":0,"type":"integer"}},"type":"object","required":["academic_year","semester","sequence","label","start_date","end_date","days_left"]},"type":"array"},"active_courses":{"items":{"additionalProperties":false,"properties":{"course_id":{"type":"integer"},"subject_name":{"type":"string"},"teacher_name":{"type":"string"},"sessions_before_next_exam":{"type":["integer","null"]},"has_learning_plan":{"type":"boolean"}},"type":"object","required":["course_id","subject_name","teacher_name","sessions_before_next_exam","has_learning_plan"]},"type":"array"},"study_plans":{"items":{"additionalProperties":false,"properties":{"plan_id":{"type":"integer"},"course_id":{"type":"integer"},"subject_name":{"type":"string"},"teacher_name":{"type":"string"},"title":{"type":"string"},"status":{"type":"string"},"plan_start":{"type":"string"},"plan_end":{"type":"string"},"total_units":{"minimum":0,"type":"integer"},"completed_units":{"minimum":0,"type":"integer"},"remaining_units":{"minimum":0,"type":"integer"},"percent_done":{"minimum":0,"maximum":100,"type":"integer"},"units_behind":{"minimum":0,"type":"integer"},"schedule_mode":{"type":"string"},"total_shortfall_sessions":{"minimum":0,"type":"integer"},"segments":{"items":{"additionalProperties":false,"properties":{"exam_sequence":{"type":["integer","null"]},"exam_label":{"type":["string","null"]},"exam_date":{"type":["string","null"]},"window_start":{"type":"string"},"window_end":{"type":"string"},"units_count":{"minimum":0,"type":"integer"},"sessions_available":{"minimum":0,"type":"integer"},"teaching_sessions":{"minimum":0,"type":"integer"},"review_reserved":{"type":"boolean"},"review_date":{"type":["string","null"]},"shortfall_sessions":{"minimum":0,"type":"integer"},"overflow_units":{"items":{"type":"string"},"type":"array"},"used_calendar_fallback":{"type":"boolean"}},"type":"object","required":["exam_sequence","exam_label","exam_date","window_start","window_end","units_count","sessions_available","teaching_sessions","review_reserved","review_date","shortfall_sessions","overflow_units","used_calendar_fallback"]},"type":"array"},"upcoming_units":{"items":{"additionalProperties":false,"properties":{"unit_id":{"type":"integer"},"title":{"type":"string"},"exam_sequence":{"type":["integer","null"]},"planned_start":{"type":"string"},"planned_end":{"type":"string"},"dates_manual":{"type":"boolean"}},"type":"object","required":["unit_id","title","exam_sequence","planned_start","planned_end","dates_manual"]},"type":"array"}},"type":"object","required":["plan_id","course_id","subject_name","teacher_name","title","status","plan_start","plan_end","total_units","completed_units","remaining_units","percent_done","units_behind","schedule_mode","total_shortfall_sessions","segments","upcoming_units"]},"type":"array"}},"type":"object","required":["student_id","masked_name","grade_id","school_registered","school_catalogued","school_name","missing_requirements","next_exam_date","next_exam_label","next_exam_days_left","upcoming_exams","active_courses","study_plans"]},"type":"array"},"links":{"additionalProperties":false,"properties":{"students":{"type":"string"},"calendar":{"type":"string"},"courses":{"type":"string"}},"type":"object","required":["students","calendar","courses"]}},"type":"object","required":["branch_id","as_of_date","truncated","students","links"]}}
```

</details>

## 主任秘書：今天四件事 · director_secretary

查單一分校今天的四件事：今天的課與點名狀態、堂數快用完該續課的課、家長在 LINE 提過排課請假補課但課表還沒變動的、提過費用但還沒開單或收款的。後兩段是比對出來的「可能還沒處理」，不是確定漏做；status 為 not_enabled 時要說分校還沒開啟，不能說沒有事。學生姓名遮罩並附編號，不含家長訊息原文。先用 whoami 確認分校編號。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"},"date":{"description":"選填，看哪一天的課，YYYY-MM-DD，今天起 7 天內（預設今天）。只影響課表那一段，其他三段都是現在的狀況","type":"string"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"date":{"description":"課表那一段的台北日期","type":"string"},"coming_today":{"description":"那一天的課：時間與點名狀態","additionalProperties":false,"properties":{"status":{"description":"not_enabled 是分校還沒開啟，查不到，不能說成沒有事","enum":["ok","not_enabled"],"type":"string"},"summary":{"description":"這一段的一句話","type":"string"},"total":{"description":"總筆數；還沒開啟時是 null","minimum":0,"type":["integer","null"]},"truncated":{"description":"true 表示 items 只列前面一部分","type":"boolean"},"items":{"items":{"additionalProperties":false,"properties":{"student":{"description":"遮罩姓名加編號；家長沒說是哪個孩子時會列出每一個","type":"string"},"sentence":{"type":"string"},"when":{"description":"多久前或多久後","type":"string"},"link":{"type":"string"}},"type":"object","required":["student","sentence","when","link"]},"type":"array"}},"type":"object","required":["status","summary","total","truncated","items"]},"renew_soon":{"description":"堂數快用完、該準備續課的課，和帳務中心的「續課待處理」相同","additionalProperties":false,"properties":{"status":{"description":"not_enabled 是分校還沒開啟，查不到，不能說成沒有事","enum":["ok","not_enabled"],"type":"string"},"summary":{"description":"這一段的一句話","type":"string"},"total":{"description":"總筆數；還沒開啟時是 null","minimum":0,"type":["integer","null"]},"truncated":{"description":"true 表示 items 只列前面一部分","type":"boolean"},"items":{"items":{"additionalProperties":false,"properties":{"student":{"description":"遮罩姓名加編號；家長沒說是哪個孩子時會列出每一個","type":"string"},"sentence":{"type":"string"},"when":{"description":"多久前或多久後","type":"string"},"link":{"type":"string"}},"type":"object","required":["student","sentence","when","link"]},"type":"array"}},"type":"object","required":["status","summary","total","truncated","items"]},"asked_not_scheduled":{"description":"家長在 LINE 提過排課、請假或補課，之後課表沒有變動","additionalProperties":false,"properties":{"status":{"description":"not_enabled 是分校還沒開啟，查不到，不能說成沒有事","enum":["ok","not_enabled"],"type":"string"},"summary":{"description":"這一段的一句話","type":"string"},"total":{"description":"總筆數；還沒開啟時是 null","minimum":0,"type":["integer","null"]},"truncated":{"description":"true 表示 items 只列前面一部分","type":"boolean"},"items":{"items":{"additionalProperties":false,"properties":{"student":{"description":"遮罩姓名加編號；家長沒說是哪個孩子時會列出每一個","type":"string"},"sentence":{"type":"string"},"when":{"description":"多久前或多久後","type":"string"},"link":{"type":"string"}},"type":"object","required":["student","sentence","when","link"]},"type":"array"}},"type":"object","required":["status","summary","total","truncated","items"]},"asked_not_billed":{"description":"家長在 LINE 提過費用，之後沒有新的繳費單或收款","additionalProperties":false,"properties":{"status":{"description":"not_enabled 是分校還沒開啟，查不到，不能說成沒有事","enum":["ok","not_enabled"],"type":"string"},"summary":{"description":"這一段的一句話","type":"string"},"total":{"description":"總筆數；還沒開啟時是 null","minimum":0,"type":["integer","null"]},"truncated":{"description":"true 表示 items 只列前面一部分","type":"boolean"},"items":{"items":{"additionalProperties":false,"properties":{"student":{"description":"遮罩姓名加編號；家長沒說是哪個孩子時會列出每一個","type":"string"},"sentence":{"type":"string"},"when":{"description":"多久前或多久後","type":"string"},"link":{"type":"string"}},"type":"object","required":["student","sentence","when","link"]},"type":"array"}},"type":"object","required":["status","summary","total","truncated","items"]}},"type":"object","required":["branch_id","date","coming_today","renew_soon","asked_not_scheduled","asked_not_billed"]}}
```

</details>
