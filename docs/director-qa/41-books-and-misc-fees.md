---
question: "書籍費、雜費可以登記、開進繳費單嗎？"
asks:
  - "書錢怎麼收"
  - "書錢要記在哪裡"
  - "講義費登記在哪"
  - "雜費可以開繳費單嗎"
  - "代收款怎麼記"
audiences: [director]
screen: tuition-collect
evidence:
  - "frontend/src/components/tuition/FeeLedgerPanel.vue:101-110"
  - "frontend/src/components/tuition/FeeLedgerPanel.vue:173-187"
  - "frontend/src/components/tuition/FeeLedgerPanel.vue:233-268"
  - "frontend/src/lib/billingDocumentView.js:78-92"
  - "backend/app/Http/Controllers/FeeLedgerController.php:19-110"
  - "backend/app/Models/FeeCharge.php:29-85"
verified_at: "2026-12-27"
status: ready
---
可以。到「帳務中心」的「代收代付」，按「新增代收款」，選類別（書籍費、教材費、雜費、其他），填項目名稱和金額，勾選學生，按「建立代收款」。可以一次幫很多學生記。

這位學生的繳費單會自動多一區「代收款（非學費）」，和學費分開列，不會加進學費總額，請家長兩邊加起來繳。

收到錢後，在「代收代付」那一筆按「收款」，填日期和方式。不要用學費的「登記收款」收書錢，會對不起來。

學費已繳清、沒有繳費單時，目前不能單獨開一張代收款的單子，請自己傳訊息給家長。
