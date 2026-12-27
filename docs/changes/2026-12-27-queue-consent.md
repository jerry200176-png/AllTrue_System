# 合併前重讀暫停狀態，讓覆核分工看得見

12 月 27 日的佇列曾把仍在等確認的變更送上主線。原本僅有交接留言提醒，合併程式也未在最後一步重讀暫停標籤。正式環境另有核准，保留平台規則與正式環境核准。

合併程式在排隊、更新分支及逐張合併時檢查狀態。變更治理清單的 T3 路徑或交付控制程式時，廣泛加自動排隊標籤不會代替明確排入。路徑比對沿用治理模組，含更名前路徑。實際操作見[合併 SOP](../sop/MERGE_SOP.md#route-each-pr-once)。

[GitHub 合併佇列](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/configuring-pull-request-merges/managing-a-merge-queue) 和 [GitLab merge trains](https://docs.gitlab.com/ci/pipelines/merge_trains/) 都驗證合併結果。沿用既有合併測試機制，批次成員失去資格時重新計算，保留原 PR 版本。[Kubernetes Tide](https://docs.prow.k8s.io/docs/components/core/tide/) 按資格收件。這裡先排除暫停與已排入的單，再讀完整檢查。

依 [Google 的覆核回應建議](https://google.github.io/eng-practices/review/reviewer/speed.html)，先確認接手者。摘要讀 GitHub 發布的當前版本檢查，明列待修、待審及已排入的單號。分工提示無核准效力。[分支保護](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches) 與[正式環境核准](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments) 各自保留。

[GitHub Actions 同時執行規則](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/control-workflow-concurrency) 預設每組只保留一個等待中的執行。將鎖移到工作層，無關標籤先略過。留言與覆核只喚起已選自動排入、仍未進入佇列的變更。保留排程、手動觸發與檢查完成事件，執行時重讀即時資料。事件篩選只節省工作，不能用來判斷是否核准。

若第一輪尚無候選項，第二輪讀到同版已合格，就沿用同一次執行建立合併測試，避免空等。遇到已選出候選項、版本改變、須單獨合併或嚴格同步模式時不適用。批次紀錄只列實際加入的成員。

12/28 補上發動缺失檢查前的核對。重讀單張分支或批次所有成員的排隊狀態與版本。查詢和實際派發之間仍有極短的時間差，已開始的工作不會取消。

經核准的[限定覆核方式](../sop/MERGE_SOP.md#claude-review-for-a-codex-opened-pr)只涵蓋由官方 Codex App 開立、Claude 未參與撰寫的版本。新規則本身須先依舊規則通過，之後逐版查雙方的新聲明和未解意見。

若須回退，先暫停受影響的自動排隊，保留既有覆核證據，回退這次程式與文件。舊版沒有最後一次暫停檢查，重開前須重新核對待合併清單。
