# 台灣聖經網 v4

新版台灣聖經網（PHP，唯讀查詢 jackpu_main 經文表）。目前部署在 bruno-lab 測試站 /var/www/tb-v4。

- 資料庫走 unix socket 認證（www-data@localhost），程式裡沒有密碼。
- 初始版本由小布 2026-12-20 從 bruno-lab 匯入（Asana 1221672383172358）。

## 新目錄（A 波，分支 legacy-redirects-a）

- `/chapter/`、`/chapter/{卷}/{章}`、`/verse/{卷}/{章}/{節}`（`/en` 英文對照）、`/daily/`、`/daily/YYYY-MM-DD`：`v4/front.php` 分派到 `v4/pages/`；資源走 `/assets/`。
- 正式／測試判斷：`v4/inc/config.php`（nginx `TB_ENV` ＋ Host 兩個都對才算正式）。英文來源：`v4/inc/english.php`（可替換，ESV 待接）。
- 測試：`php tests/run_legacy_unit.php`、`php tests/run_layout_unit.php`、`bash tests/http_legacy.sh <v4> <舊站> tests/legacy_cases.tsv tests/sample_cases.tsv`（抽樣檔由 `sudo -u www-data php tools/gen_sample_cases.php` 產生）。
- 正式主機準備與送審附件：`docs/v4_wave_a_prod_prep.md`。
