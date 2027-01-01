# 每週資安掃描

唯讀。看 git 裡某一個提交，不執行專案程式，不連正式主機。唯一的連線是 `api.osv.dev`，只送套件名稱和版本。
整體有哪些入口，看 [`docs/security/THREAT_MODEL.md`](../../docs/security/THREAT_MODEL.md)。

## 查什麼

| 項目 | 怎麼查 | 看不到什麼 |
|---|---|---|
| 套件已知漏洞 | 讀進庫的 composer、npm 鎖定檔和 `requirements*.txt`，問 OSV。沒鎖版本的另外列 | GitHub Actions、Docker 映像、作業系統套件；有公告也不代表我們用到那個功能 |
| 寫死的金鑰 | 14 種固定格式、像密碼的字串、不該進庫的檔名 | git 舊歷史、圖片和壓縮檔、拆開或編碼過的值、格式外又不像亂數的密碼 |
| 查詢沒看到校區 | 從 migration 和 Model 推出哪些表屬於校區，再看後端查詢旁邊有沒有校區檢查 | 檢查寫錯、檢查放在別的檔案、模型關聯查詢、背景指令。這是線索，多數是誤報 |
| 路由沒有登入或角色 | 解析 `backend/routes`（含巢狀群組、陣列寫法、`require`），分開算「沒登入」和「有登入沒角色」 | 控制器裡自己驗的登入（會列出來，要人看）；檢查掛了但寫錯 |

已有的每次 PR 檢查（gitleaks、`composer audit`、`npm audit`、PHPStan）照舊，這支是每週補看全庫。

報告最後固定列兩區：「跟上週比」（已解決／還在／新出現各幾項，只算查完的項目；沒給基準檔就寫無法比較）和「這次沒測什麼」（固定的涵蓋缺口，加上這次沒查完的項目）。

## 怎麼跑

```bash
python3 -B scripts/security/weekly_security_sweep.py --selfcheck      # 先自我檢查，離線
git fetch origin main
python3 -B scripts/security/weekly_security_sweep.py --rev origin/main \
  --baseline <私有庫>/knowledge/security/baseline.json \
  --details-out <私有庫>/knowledge/security/latest.json
```

由既有的早上雲端工作每週一多跑這兩步，不另開排程或 workflow。看完後把 `latest.json` 補上判斷（`verdict`、`note`），改名成 `baseline.json`，下週就只會提醒新的；判斷會自動帶過去。

| 結束碼 | 意思 | 要做什麼 |
|---|---|---|
| 0 | 查完，沒有新的 | 不用做 |
| 1 | 查完，有要人看的 | 在私有庫看明細 |
| 2 | 沒查完或壞掉 | 修好重跑，不能當成沒問題 |

## 規則

- 畫面只印數字、完成狀態、提交編號，可以貼在公開的地方。數字是「待核」，不是確認的漏洞。
- 明細和基準檔不准放在這個庫。指到這裡、它的 worktree、別份複本，或用連結繞進來，都會拒絕。
- 找到的金鑰值不寫在任何地方，只記檔案、行號、樣式名稱。
- 找不到輸入（沒有鎖定檔、讀不到路由、推不出校區資料表）算沒查完，不算零。
- 改了掃描程式就要跑 `--selfcheck`；加新的檢查，要同時加「會抓到」和「不該抓」的假資料。
