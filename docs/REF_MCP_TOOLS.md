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

用關鍵字搜尋適用的教職員功能更新，取得標題、日期和摘要。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"query":{"description":"要查的詞，例如「請假」「各科輪流排」","minLength":1,"maxLength":100,"type":"string"},"limit":{"default":5,"minimum":1,"maximum":10,"type":"integer"}},"type":"object","required":["query"],"additionalProperties":false},"outputSchema":{"properties":{"results":{"maxItems":10,"items":{"additionalProperties":false,"properties":{"title":{"type":"string"},"date":{"type":"string"},"text":{"maxLength":300,"type":"string"}},"type":"object","required":["title","date","text"]},"type":"array"}},"type":"object","required":["results"]}}
```

</details>

## 意見與建議 · my_reports

查本人近期回報與最後回覆時間，保留未讀。has_more 表示只列部分。logged_not_done 表示已記錄還沒做，resolved 待驗收，closed 結案未必修好。

<details><summary>輸入與結果格式</summary>

```json
{"inputSchema":{"properties":{"limit":{"default":10,"minimum":1,"maximum":20,"type":"integer"}},"type":"object","additionalProperties":false},"outputSchema":{"properties":{"has_more":{"type":"boolean"},"reports":{"maxItems":20,"items":{"additionalProperties":false,"properties":{"id":{"type":"integer"},"status":{"type":"string"},"logged_not_done":{"type":"boolean"},"created_at":{"type":["string","null"]},"updated_at":{"type":["string","null"]},"last_staff_reply_at":{"type":["string","null"]}},"type":"object","required":["id","status","logged_not_done","created_at","updated_at","last_staff_reply_at"]},"type":"array"}},"type":"object","required":["has_more","reports"]}}
```

</details>
