# 全真系統：有哪些入口、誰在守

> 2026-12-28｜雲端 Claude（Anthropic）｜對照提交 `b715e6473`。每季或新增入口時更新。
> 這一頁是總覽。細節看既有文件：[家長綁定](PARENT_BINDING_THREAT_MODEL.md)、[帳號權限盤點](IAM_ACCESS_REVIEW.md)、[個資清單](PII_DATA_INVENTORY.md)、[年度自查](ASVS_L1_2026.md)、[稽核紀錄](AUDIT_LOG_COVERAGE_MATRIX.md)、[AI 能看什麼](../REF_AI_DATA_ACCESS_RULES.md)。
> 發現問題請照 [`SECURITY.md`](../../SECURITY.md) 私下通報，不要開公開 issue。

**要保護的**：學生與家長個資、繳費與薪資、點名與排課紀錄、登入憑證。
**要防的**：路人亂試、別的家長、別校員工、被盜的帳號或裝置、被竄改的套件、被誤導或權限過大的 AI。

「檢討方向」每一列都會寫，只是下次要檢查的主題，**不代表那裡有漏洞**。具體內容放在私有庫。

| 入口 | 碰得到什麼 | 現在的防護（檔案） | 檢討方向 |
|---|---|---|---|
| 員工登入 | 依角色：本校學生、帳務、薪資；總部是全部分校 | 連錯會鎖、登入 7 天到期、可遠端登出（[`AuthController`](../../backend/app/Http/Controllers/AuthController.php)）；身分只認登入憑證（[`AttachAuthUser`](../../backend/app/Http/Middleware/AttachAuthUser.php)）；角色（[`RequireRole`](../../backend/app/Http/Middleware/RequireRole.php)）、校區（[`RequireCampus`](../../backend/app/Http/Middleware/RequireCampus.php)）、薪資頁 PIN（[`RequirePin`](../../backend/app/Http/Middleware/RequirePin.php)） | 身分與權限；細節在私有庫 |
| 員工申請帳號、忘記密碼 | 只能建立待審帳號或申請 | 核准後才有權限（[`DirectorAccountController`](../../backend/app/Http/Controllers/DirectorAccountController.php)）；回覆不透露帳號有沒有（[`PasswordResetRequestController`](../../backend/app/Http/Controllers/PasswordResetRequestController.php)） | 濫用防護；細節在私有庫 |
| 家長入口（手機或 LINE） | 自己孩子的課程、評量、成績、帳單 | 每次請求都查還有沒有效、是不是自己的孩子（[`ParentPortalController`](../../backend/app/Http/Controllers/ParentPortalController.php)、[`ParentGuardianAccessService`](../../backend/app/Services/ParentBinding/ParentGuardianAccessService.php)） | 身分確認，見家長綁定文件；其餘在私有庫 |
| LINE 傳進來的訊息 | 綁定家長、家長提問 | 驗 LINE 簽章，沒設定就拒收（[`LineWebhookController`](../../backend/app/Http/Controllers/LineWebhookController.php)）；一次性配對碼（[`LinePairingService`](../../backend/app/Services/ParentBinding/LinePairingService.php)） | 綁定流程；細節在私有庫 |
| Telegram 傳進來的訊息 | 綁定通知對象 | 驗密語，沒設定就拒收（[`TelegramWebhookController`](../../backend/app/Http/Controllers/TelegramWebhookController.php)）；只收一次性綁定碼（[`TelegramBindCodeService`](../../backend/app/Services/ParentBinding/TelegramBindCodeService.php)） | 綁定流程；細節在私有庫 |
| 刷卡機（刷卡、拍照） | 寫點名與打卡、送照片給家長 | 每校一把憑證、有次數上限（[`SwipeRfidController`](../../backend/app/Http/Controllers/SwipeRfidController.php)）；舊裝置用裝置金鑰（[`ApiKeyAuth`](../../backend/app/Http/Middleware/ApiKeyAuth.php)） | 裝置憑證保管；細節在私有庫 |
| 限時連結 | 刷卡照片、回報附件、聊天附件 | 網址有簽章、會過期；附件不是圖片就強制下載（[`BugReportController`](../../backend/app/Http/Controllers/BugReportController.php)、[`ChatController`](../../backend/app/Http/Controllers/ChatController.php)） | 連結外流；細節在私有庫 |
| 公開頁面與問班表單 | 分校、科目名稱；只能送出問班資料 | 只回公開欄位、表單限次數（[`api.php`](../../backend/routes/api.php)、[`AdmissionInquiryController`](../../backend/app/Http/Controllers/AdmissionInquiryController.php)） | 濫用防護；細節在私有庫 |
| 員工用 AI 查資料（MCP） | 唯讀、姓名遮罩、限自己的分校 | 名單內帳號才能連、憑證不能用在別處、有稽核（[`McpGate`](../../backend/app/Http/Middleware/McpGate.php)、[`McpOAuth`](../../backend/app/Services/Mcp/McpOAuth.php)、[`StaffReadProduct`](../../backend/app/Mcp/StaffReadProduct.php)） | 授權範圍；細節在私有庫 |
| 維護用 AI 唯讀查詢 | 系統回報與附件、業務表的數字和代碼 | 只能讀列出的路由、每次留紀錄、可撤銷（[`RestrictAccessTokenScope`](../../backend/app/Http/Middleware/RestrictAccessTokenScope.php)、[`AuthenticateTriageToken`](../../backend/app/Http/Middleware/AuthenticateTriageToken.php)） | 憑證保管、讀取範圍；細節在私有庫 |
| 受控資料修正（POP） | 提出並試算正式資料的修正 | 機器只能提案和試算（[`PopMachineAuth`](../../backend/app/Http/Middleware/PopMachineAuth.php)、[`PopOperationController`](../../backend/app/Http/Controllers/PopOperationController.php)） | 核准分工；細節在私有庫 |
| 送到外部的模型 | 遮過的一句排課指令 | 只留認得的字、預設關閉（[`SentenceMask`](../../backend/app/Support/SentenceMask.php)、[說明](../REF_ASSISTANT_MODEL.md)） | 遮罩完整度；細節在私有庫 |
| 部署與維運流程（GitHub Actions） | 正式主機與資料庫 | 只用 GitHub 提供的機器（[說明](../REF_CI_RUNNER_TOPOLOGY.md)）；主機金鑰放在受保護環境、上線看風險（[`deploy.yml`](../../.github/workflows/deploy.yml)、[`autonomy_gate.py`](../../scripts/governance/autonomy_gate.py)）；清單（[inventory](../governance/PRODUCTION_WORKFLOW_INVENTORY.json)） | 權限範圍；細節在私有庫 |
| 寫程式的 AI | 程式碼、PR；不能碰正式主機 | 禁令與指令攔截（[`settings.json`](../../.claude/settings.json)、[`guard_bash.py`](../../.claude/hooks/guard_bash.py)）；合併前要覆核（[`review-gate.yml`](../../.github/workflows/review-gate.yml)）；[能力清單](../governance/AGENT_CAPABILITY_REGISTRY.md) | 權限範圍、被誤導；細節在私有庫 |
| 套件與外部程式 | 跟著進到系統裡 | 每個 PR 查套件與金鑰（[`ci.yml`](../../.github/workflows/ci.yml)、[`secret-scan.yml`](../../.github/workflows/secret-scan.yml)）；每週補掃（[`osv-scanner.yml`](../../.github/workflows/osv-scanner.yml)、[掃描程式](../../scripts/security/README.md)） | 供應鏈；細節在私有庫 |
| 主機與備份 | 全部資料 | 每天檢查主機設定（[`pi-health.yml`](../../.github/workflows/pi-health.yml)、[說明](RUNBOOK_HOST_HARDENING_VERIFICATION.md)）；備份（[`nightly-backup.sh`](../../scripts/nightly-backup.sh)） | 對外服務、備份保管；細節在私有庫 |

**改到這些要回來更新**：新增不用登入的路由、新的外部連線、新的憑證種類、AI 多了新權限。
