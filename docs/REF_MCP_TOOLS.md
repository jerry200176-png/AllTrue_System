# AllTrue 教職員唯讀工具

> 由核准的讀取操作產生。從 backend 執行 `php artisan mcp:catalog > ../docs/REF_MCP_TOOLS.md` 更新。
> 加上 --json 可取得 MCP 契約。這是開發用目錄，實際可用工具由連線時的權限決定。

## 身分 · whoami

查自己的角色與可見分校，含分校編號和名稱。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"type":"object","properties":{},"additionalProperties":false},"outputSchema":{"properties":{"role":{"type":"string"},"all_campuses":{"type":"boolean"},"campuses":{"items":{"additionalProperties":false,"properties":{"id":{"type":"integer"},"name":{"type":"string"}},"type":"object","required":["id","name"]},"type":"array"}},"type":"object","required":["role","all_campuses","campuses"]}}
```

</details>

## 教職員更新 · search_help

查操作說明，依身分回傳更新標題、日期和摘要。無法查即時狀態或代操作。無相符說明請澄清。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"query":{"description":"操作關鍵字或中文問句，例如「各科輪流排」「預排課會算進點名進度嗎？」","minLength":1,"maxLength":100,"type":"string"},"limit":{"default":5,"minimum":1,"maximum":10,"type":"integer"}},"type":"object","required":["query"],"additionalProperties":false},"outputSchema":{"properties":{"results":{"maxItems":10,"items":{"additionalProperties":false,"properties":{"title":{"type":"string"},"date":{"type":"string"},"text":{"maxLength":300,"type":"string"}},"type":"object","required":["title","date","text"]},"type":"array"}},"type":"object","required":["results"]}}
```

</details>

## 意見與建議 · my_reports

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
