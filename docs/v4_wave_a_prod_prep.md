# v4 A 波：正式主機準備清單與送審附件

票 1221672383170955｜小布 工作線 2026-12-26｜分支 `legacy-redirects-a`｜**全部是草稿，正式站沒有動**

## 一、vm05 要準備的（依序；每步記主機操作紀錄）

| # | 項目 | 檔案／指令 | 誰按 |
|---|---|---|---|
| 1 | 裝 php8.3-fpm（＋php8.3-mysql、php8.3-mbstring、php8.3-intl、php8.3-opcache） | 12/27 06:3x 主工作階段 | 熊哥已按 |
| 2 | php-fpm **v4 專用 pool**：`pm = dynamic`、`pm.max_children = 8`、只聽 `/run/php/php8.3-fpm-tbv4.sock`、`request_terminate_timeout = 15s`、`display_errors off`、open_basedir；X-Powered-By 由 nginx `fastcgi_hide_header` 拿掉（不動預設 www.conf） | `deploy/vm05_deploy_wave_a.sh fpm` → `/etc/php/8.3/fpm/pool.d/tbv4.conf` | 主工作階段 |
| 3 | DB 唯讀帳號 `www-data@localhost IDENTIFIED VIA unix_socket`，只給 8 張表 SELECT：chinesebible、cniv_book、dailyverse、englishbible、asv、ylt、bbe、web（**不給 Member 或任何會員表、不給寫入**） | `deploy/db/grants_wave_a.DRAFT.sql`（含執行前後驗證與還原） | 上線前問熊哥 |
| 4 | 部署目錄 `/var/www/tb-v4/releases/<sha12>`＋`current` 連結（可回退上一個版本）；擁有者 root、php-fpm 只讀 | `deploy/vm05_deploy_wave_a.sh code`（12/26 寫好，bruno-lab 模擬通過） | 主工作階段 |
| 5 | nginx 第一段：新目錄 `^~ /chapter/ /verse/ /daily/`、`^~ /assets/`、`= /__tb_old` | `deploy/vm05_deploy_wave_a.sh nginx-pre`（render 草稿到 snippets、site 檔插一行） | 送審通過後 |
| 6 | nginx 第二段（A 波上線那一刻）：`include …/tbv4_legacy_locations.conf`＋`snippets/tbv4_legacy_handler.conf` | `deploy/vm05_deploy_wave_a.sh nginx-live`；回滾 `deploy/vm05_rollback_wave_a.sh --to pre／none／--release previous` | 熊哥按 A 波上線 |
| 7 | Cloudflare：確認 `/chapter/ /verse/ /daily/` 的 PHP 回應不被整頁快取（頁面送 `Cache-Control: no-cache`；301 送 `public, max-age=3600`） | CF 規則唯讀檢查 | — |

上線前還要在 vm05 唯讀確認（今晚 19–21 時有 DB 維護，留到之後）：
- `dailyverse` 366 個月日（含 0229）都有、BibleID 都對得到 chinesebible（測試站 366/366；正式站 29,926 列比測試站多，要確認同一個月日沒有兩列）。
- 五張英文表的 Book/Chapter/Verse 沒有索引（測試站實測每節約 3 萬列掃描、單頁 18 ms 內）；正式站量大時要不要加索引另案問。

部署步驟細節、回滾與上線驗收清單：`docs/v4_wave_a_acceptance.md`（可執行版 `tests/prod_acceptance.sh`）。

## 二、環境判斷（noindex／GA4）

`v4/inc/config.php`：**nginx 的 `fastcgi_param TB_ENV prod` 而且 Host＝`taiwanbible.com`** 兩個都成立才是正式（不加 noindex、輸出 GA4 `G-D4MDB9RZZM`）；其他一律當測試（noindex、沒有 GA4）。canonical 一律 `https://taiwanbible.com/…`。404 頁 noindex、沒有 canonical。

## 三、1/4 送審要附的東西

1. diff：`git diff 87b4379..legacy-redirects-a`（main 到本分支，共用基礎＋本輪）。審查重點：`v4/inc/legacy_lib.php`（轉址判斷）、`v4/inc/routes.php`（新網址正規化與 404）、`v4/inc/config.php`＋`layout.php`（正式／測試判斷）、`v4/inc/english.php`（英文來源介面，所有 SQL 參數化、表名寫死）、`deploy/nginx/prod/*`、`deploy/db/grants_wave_a.DRAFT.sql`。
2. 測試結果：`php tests/run_legacy_unit.php`（93 項）、`php tests/run_layout_unit.php`（19 項）、`bash tests/http_legacy.sh … tests/legacy_cases.tsv tests/sample_cases.tsv`（12/26 實跑 2,283 項全過）、站內連結抽查（114 頁 981 個連結全 200）。
3. 轉址對照表 `docs/redirects.tsv`（7 條 on、2 條 hold：英文單節／英文每日等 ESV）。
4. 承接比例：GA4 前 200 中 A 波上線規則的路徑佔 21.4%、英文 hold 佔 4.7%。
5. 已知限制：測試站是 PHP 8.5、正式站會是 8.3（程式沒有用 8.4 以後的語法，但沒有在 8.3 實跑過）；英文第一波只有本機公版（KJV、WEB、ASV、ERV、BBE、YLT），NIV／NKJV 有授權聲明不放，ESV 由另一條工作線接（`TB_EN_SOURCES` 的 ESV 打開即可）。
