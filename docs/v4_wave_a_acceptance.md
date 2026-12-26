# v4 A 波：vm05 部署步驟與上線驗收清單

票 1221672383170955｜小布 工作線 2026-12-26｜**正式站沒有動；以下是送審通過、熊哥按鈕後才照做的步驟**

可執行版本：`tests/prod_acceptance.sh pre|live|none`（外部 curl，預設打 https://taiwanbible.com）。
本清單與腳本已在 bruno-lab 模擬 vm05（127.0.0.1:8094）跑過，見文末「模擬結果」。

## 零、部署步驟（vm05，主工作階段執行，每步記主機操作紀錄）

    # 本機：產 tar（不加 --prefix）
    git archive --format=tar.gz -o tbv4-<sha12>.tar.gz <sha>
    sha256sum tbv4-<sha12>.tar.gz
    scp tbv4-<sha12>.tar.gz vm05:
    # vm05：只解出 deploy/ 來跑腳本（程式由腳本自己放）
    mkdir -p ~/tbv4-deploy && tar -xzf tbv4-<sha12>.tar.gz -C ~/tbv4-deploy deploy

| 步驟 | 指令（vm05） | 改了什麼 | 何時 |
|---|---|---|---|
| 1 程式 | `sudo bash ~/tbv4-deploy/deploy/vm05_deploy_wave_a.sh code --tar ~/tbv4-<sha12>.tar.gz --commit <sha> --sha256 <值>` | `/var/www/tb-v4/releases/<sha12>`（root、755/644、內容 sha256 清單）＋ `current` 連結 | 送審通過後 |
| 2 pool | `sudo bash /var/www/tb-v4/current/deploy/vm05_deploy_wave_a.sh fpm` | `/etc/php/8.3/fpm/pool.d/tbv4.conf`：`pm.max_children = 8`、只聽 `/run/php/php8.3-fpm-tbv4.sock`、www-data、display_errors off、open_basedir、request_terminate_timeout 15s | 同上 |
| 3 DB 帳號 | `deploy/db/grants_wave_a.DRAFT.sql`（另案，熊哥按） | www-data@localhost 走 unix_socket，8 張表 SELECT | 上線前問熊哥 |
| 4 nginx 第一段 | `sudo bash /var/www/tb-v4/current/deploy/vm05_deploy_wave_a.sh nginx-pre` | `/etc/nginx/snippets/tbv4_front.conf`、`tbv4_wave_a.conf`；site 檔 `server_name taiwanbible.com;` 之後插**一行** include | 小薇在正式站驗新目錄之前 |
| 5 nginx 第二段 | `sudo bash /var/www/tb-v4/current/deploy/vm05_deploy_wave_a.sh nginx-live` | 再加 `tbv4_legacy_handler.conf`、`tbv4_legacy_locations.conf` | **熊哥按 A 波上線** |

腳本行為（每一步都一樣）：
- 先算「應該長怎樣」，與主機現況相同就印「沒有變更」、不 reload（可重複執行）。
- 改檔前備份到 `/root/bruno_backups/tbv4_wave_a/<時間>-<動作>-<pid>/`（含 MANIFEST：哪些檔原本存在、哪些原本沒有）；第一次動 site 檔前另存 `ORIGINAL_site.conf`。
- nginx：`if nginx -t; then reload; else 依備份還原這一步全部檔案; fi`，還原後再跑一次 nginx -t；reload 後用 `nginx -T` 確認新檔有載入。
- php-fpm：`php-fpm8.3 -t` 通過才 reload，否則還原；reload 後等 socket 出現。
- 前置檢查：site 檔是實體檔、插入點剛好出現 1 次、同一個 server（site 檔＋它 include 的檔）裡沒有別的 `/chapter/ /verse/ /daily/ /assets/ /__tb_old` location、php-fpm socket 在、`www-data` 讀得到 `cniv_book`（66）。
- 每個 fastcgi_pass 都要指到 v4 pool 的 socket（nginx -t 不檢查 socket，指錯只會上線後 502）。
- 換版：`code` 放新版會順便 reload php-fpm（清 opcache／realpath 快取）；新版的 nginx 片段若與線上不同會提醒再跑 nginx-pre／nginx-live。

回滾（`deploy/vm05_rollback_wave_a.sh`，同一套備份與自動還原）：

| 情況 | 指令 | 結果 |
|---|---|---|
| 舊網址轉址有問題 | `sudo bash …/vm05_rollback_wave_a.sh --to pre` | 拿掉第二段，舊網址回舊站；新目錄照常 |
| v4 整個撤 | `sudo bash …/vm05_rollback_wave_a.sh --to none` | site 檔那一行、四個 snippets、pool 全拿掉（程式目錄保留；`--purge-code` 才刪、先打包）；結束時比對 site 檔與 ORIGINAL |
| 新版程式有錯 | `sudo bash …/vm05_rollback_wave_a.sh --release previous` | current 切回上一版並 reload php-fpm |

⚠️ 回滾指令用 `/var/www/tb-v4/current/deploy/` 那份；`--to none --purge-code` 會刪掉它自己所在的目錄，要在 `~/tbv4-deploy/deploy/` 跑。

## 一、第一段（nginx-pre）之後：外部驗收

`bash tests/prod_acceptance.sh pre`（從 vm05 以外的機器跑，經 Cloudflare）

1. 新路徑 200：`/chapter/`、`/chapter/JHN/3`、`/chapter/JHN/3?v=NCV`、`/verse/JHN/3/16`、`/verse/JHN/3/16/en`、`/daily/`、`/daily/2024-02-29`、`/assets/app.css`（text/css）、`/assets/logo_small.jpg`
2. 正規化：`/chapter` → 301 `/chapter/`；`/chapter/jhn/3` → 301 `/chapter/JHN/3`
3. 404：`/chapter/JHN/22` 站內 404 且 noindex；`/assets/front.php` 404
4. **舊網址暫不轉**：7 條規則各一個代表網址（readChapter web／m／無前綴、chineseVerse 卷章節／ID、bibleVerseTool、dailyverse 今天／日期／ID）都**沒有** 301 到新目錄、沒有 `X-TB-Legacy` 標頭
5. 一律留舊站：NIV 譯本、不認得的參數、englishVerse、dailyVerseEng（英文兩條 hold）
6. **正式站沒有 noindex、有 GA4**：頁面無 `<meta name="robots" content="noindex">`、有 `G-D4MDB9RZZM`、canonical＝`https://taiwanbible.com/chapter/JHN/3`
7. 標頭：沒有 `X-Powered-By`；頁面 `Cache-Control: no-cache`；Cloudflare `cf-cache-status` 不是 HIT
8. 既有頁不受影響：`/`、`/web/imgs/cross.gif`、`/m/`
9. 主機端（vm05，唯讀）：`sudo nginx -T | grep -c 'tbv4_'`、`systemctl status php8.3-fpm`、`ls -l /run/php/php8.3-fpm-tbv4.sock`、上線後 15 分鐘看 `/var/log/nginx/error.log` 有沒有 `tbv4`／`fastcgi` 錯誤、`/var/log/php8.3-fpm.log`、MariaDB `Threads_connected` 與上線前比

**測試站要有 noindex、沒有 GA4**（同一份程式、TB_ENV 不是 prod 或 Host 不是 taiwanbible.com）：

    ssh bruno-lab "curl -s http://127.0.0.1:8093/chapter/JHN/3 | grep -c 'name=\"robots\" content=\"noindex\"'"   # 應 1
    ssh bruno-lab "curl -s http://127.0.0.1:8093/chapter/JHN/3 | grep -c G-D4MDB9RZZM"                           # 應 0
    curl -s https://beta.taiwanbible.com/v4/ | grep -c noindex                                                    # 應 ≥1（/v4/ 預覽永遠 noindex）

## 二、第二段（nginx-live，熊哥按 A 波上線）之後

`bash tests/prod_acceptance.sh live`

- 7 條規則各代表網址：**301 且 Location 完全等於預期**（例 `/web/bible/readChapter.jsp?Book=43&Chapter=3` → `/chapter/JHN/3`、`/m/bible/dailyverse.jsp?date=20240229` → `/daily/2024-02-29`），帶 `X-TB-Legacy`；落地頁 200
- 一律留舊站的四類仍不轉；第一段的 1～8 項照樣要過
- 上線後 24 小時：GA4 即時看得到 `/chapter/`、`/verse/`、`/daily/` 瀏覽；nginx 存取紀錄裡新目錄 404 比例；Search Console 之後另案

## 三、回滾之後

`bash tests/prod_acceptance.sh none`：`/chapter/JHN/3` 等不再是 v4 頁、`/assets/app.css` 不是 v4 的檔、舊網址不轉。（`--to pre` 的回滾用 `prod_acceptance.sh pre` 驗。）

## 四、模擬結果（bruno-lab，2026-12-26 20:11～20:13，第 5 輪 62 項全過）

`tests/deploy_sim/run_sim.sh`：用**同一支**部署腳本、`--env-file` 指到模擬環境（`/opt/tbv4sim`、127.0.0.1:8094、獨立 php-fpm master、site 檔照 vm05 結構：server 層 regex location 在 server_name 前、靜態檔 regex＋`try_files @tomcat`、`location /` 在最後），跑完自動拆除。不碰 8093、tb-v4、tb-v4-next、系統 php8.5-fpm。

涵蓋：code／fpm／nginx-pre／nginx-live 各跑兩次（第二次無變更、受管檔案指紋不變）；第一段 53 組舊網址全部等同舊站直連；第二段完整整合測試 2,278 項（legacy_cases＋sample_cases，`NO_V4=1`）；本清單腳本 pre／live／none 三段；**真的讓 nginx -t 失敗**（proxy_pass 多一個參數）→ 自動還原、受管檔案回到改前、線上仍是第二段；換版 A→B→previous→B；release 內容被改會被擋；回滾 `--to pre`、`--to none` 各兩次，site 檔與部署前**逐位元組相同**、snippets 與 pool 全清、socket 消失；回滾後可從乾淨狀態重新部署。紀錄：`~/agent-work/hostops/tbv4_deploy_sim_20261226.txt`（本機）。

數字：模擬總項 62／62；第一段舊網址＋固定項目 78／78；第二段整合測試 2,278／2,278；驗收腳本 pre 36／36、live 45／45、none 5／5。

模擬抓到並已修的兩個問題：
- 換回舊版（草稿還寫舊 socket 路徑）時 nginx -t 照樣通過、上線後才 502 → render 同時認新舊寫法，並加「每個 fastcgi_pass 都要指到 v4 pool」的檢查。
- nginx reload 是非同步的，reload 後立刻驗會打到舊 worker → 腳本 reload 後等 2 秒。

⚠️ 測試副作用：交回舊站（Tomcat）的請求會讓測試站舊 JSP 漏 DB 連線（wait_timeout 8 小時）。第 4 輪部署失敗後整合測試把請求全丟給舊站，把測試站 MariaDB 151 條連線吃滿、8093 回 503；已手動 KILL 閒置的 tblab 連線恢復，並讓模擬在關鍵步驟失敗時立即中止。正式站同一批舊 JSP 也會漏，但 v4 不增加交回舊站的量（本來就打舊站的請求才會交回）。

⚠️ 沒有模擬到的：
- **PHP 8.3**：bruno-lab 只有 8.5（`php-fpm8.5`），既有 docker 映像也都沒有 PHP；依規定不裝套件。以靜態檢查代替：程式只用到 8.1 以前的語法（`never`、`str_starts_with`／`str_contains`），grep 不到 8.4／8.5 才有的函式與語法（`array_find`／`array_any`／`mb_trim`／property hooks／`private(set)`／`|>`／`#[\NoDiscard]`／`clone with`／`new X()->`）。vm05 若有 `php8.3` CLI，`code` 步驟會自動 `php -l` 全部檔案，失敗不切換。
- **php-fpm 的 systemd reload**：模擬用獨立 master（`kill -USR2`），正式站是 `systemctl reload php8.3-fpm`；正式站另有預設 www pool，拿掉 v4 pool 後 master 照常（模擬放了一個閒置 pool 對應）。
- **Cloudflare**：模擬環境沒有，`cf-cache-status` 那項只在打正式網址時才驗。
