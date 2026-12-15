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

查操作說明，依身分回傳更新標題、日期和摘要。無法查即時狀態或代操作。無相符說明請澄清。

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

查單一分校今日點名、未來 7 天排課覆蓋、未入帳課程數與優先待處理事項（含 AllTrue 直達連結，無學生個資）。先用 whoami 確認分校編號。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"}},"type":"object","required":["branch_id"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"date":{"description":"台北日期","type":"string"},"today_roll_call":{"additionalProperties":false,"properties":{"roll_call_total":{"minimum":0,"type":"integer"},"pending":{"minimum":0,"type":"integer"},"settled":{"minimum":0,"type":"integer"},"projected":{"minimum":0,"type":"integer"},"leave_requested":{"minimum":0,"type":"integer"},"rescheduled":{"minimum":0,"type":"integer"},"suspended":{"minimum":0,"type":"integer"},"ended_unmarked":{"minimum":0,"type":"integer"}},"type":"object","required":["roll_call_total","pending","settled","projected","leave_requested","rescheduled","suspended","ended_unmarked"]},"sessions_next_7d":{"description":"未來 7 天已排定堂數","minimum":0,"type":"integer"},"unpaid_active_courses":{"description":"進行中但尚未確認入帳的課程數","minimum":0,"type":"integer"},"stranded_sessions":{"description":"已付費但尚未排進未來課表的堂數","minimum":0,"type":"integer"},"trust_score":{"minimum":0,"maximum":100,"type":"integer"},"trust_status":{"type":"string"},"critical_count":{"minimum":0,"type":"integer"},"warning_count":{"minimum":0,"type":"integer"},"action_items":{"items":{"additionalProperties":false,"properties":{"key":{"type":"string"},"severity":{"type":"string"},"title":{"type":"string"},"next_step":{"type":"string"},"link":{"type":"string"}},"type":"object","required":["key","severity","title","next_step","link"]},"type":"array"},"links":{"additionalProperties":false,"properties":{"attendance":{"type":"string"},"calendar":{"type":"string"},"billing":{"type":"string"},"courses":{"type":"string"}},"type":"object","required":["attendance","calendar","billing","courses"]}},"type":"object","required":["branch_id","date","today_roll_call","sessions_next_7d","unpaid_active_courses","stranded_sessions","trust_score","trust_status","critical_count","warning_count","action_items","links"]}}
```

</details>

## 老師排課空檔 · find_available_slots

查單一分校某日老師的可排課空檔與跨校忙碌容量，可指定老師姓名、時段與班型（無學生個資）。先用 whoami 確認分校編號。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"branch_id":{"description":"從 whoami 核對的單一分校編號","minimum":1,"type":"integer"},"date":{"description":"欲查詢的台北日期，格式 YYYY-MM-DD","type":"string"},"teacher_name":{"description":"選填，老師姓名關鍵字","minLength":1,"maxLength":40,"type":"string"},"start_time":{"description":"選填，想確認的開始時間 HH:MM（需與 end_time 並用）","type":"string"},"end_time":{"description":"選填，想確認的結束時間 HH:MM（需與 start_time 並用）","type":"string"},"class_type":{"description":"班型：one_on_one、one_on_two、one_on_three 或 group","default":"one_on_one","enum":["one_on_one","one_on_two","one_on_three","group"],"type":"string"}},"type":"object","required":["branch_id","date"],"additionalProperties":false},"outputSchema":{"properties":{"branch_id":{"minimum":1,"type":"integer"},"date":{"type":"string"},"class_type":{"type":"string"},"requested_window":{"type":["string","null"]},"truncated":{"type":"boolean"},"teachers":{"items":{"additionalProperties":false,"properties":{"teacher_id":{"type":"integer"},"teacher_name":{"type":"string"},"window_available":{"type":"boolean"},"free_windows":{"items":{"additionalProperties":false,"properties":{"start_time":{"type":"string"},"end_time":{"type":"string"}},"type":"object","required":["start_time","end_time"]},"type":"array"},"busy_slots":{"items":{"additionalProperties":false,"properties":{"start_time":{"type":"string"},"end_time":{"type":"string"},"same_campus":{"type":"boolean"},"class_type":{"type":"string"},"remaining_capacity":{"minimum":0,"type":"integer"}},"type":"object","required":["start_time","end_time","same_campus","class_type","remaining_capacity"]},"type":"array"}},"type":"object","required":["teacher_id","teacher_name","window_available","free_windows","busy_slots"]},"type":"array"},"calendar_link":{"type":"string"}},"type":"object","required":["branch_id","date","class_type","requested_window","truncated","teachers","calendar_link"]}}
```

</details>
