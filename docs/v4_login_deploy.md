# v4 會員登入（乙）正式站上線與還原步驟（DEPLOY）

- 票：1221671980614421（母票 1221672383170955）。作者：小布 工作線 2027-01-02。狀態：**第二版（回應大沈第二關不通過三點，2027-01-03），送兩審中，正式站未動**
- 審過的程式：v4-login-yi `9fe490d`（大沈 12/30 通過、小雙 1/2 通過、小薇 12/30 測試站 r3 通過）
- 本次要上的版本：分支 `v4-login-deploy` **`89c4089`**（第一版 482c6eb＋第二關三點修正）＝9fe490d＋上線工具（第一節②③④）＋/auth 衝突檢查＋併入 A 波 `legacy-redirects-a-r2@d10a1c8`（A 波 r3，小雙、小霏兩關通過、1/6 上線版；第一節⑥）；v4 登入程式（auth.php、inc/auth.php、v4sso.jsp）與 9fe490d 相同
  - `git archive` tar：`tbv4-89c4089a3cf1.tar.gz`，sha256 `c2f05878871a8c46f136af7be3c2f35c73f981aa4ade6e144c418b83da37ad3a`
  - 🔴 相依：**A 波 r3（d10a1c8，1/6 上線）要先上，或與本文件同批上**；current 若不是 r3 以後，停（第三節 3-2 有檢查）
  - 舊站新檔 `deploy/oldsite/web/v4sso.jsp`，sha256 `260972b38250938eb7644bee6c716e45a9d269fcc95055a2da25ced84217bb26`（與測試站現行檔相同）
- 流程與設計：`docs/v4_login_sso.md`；A 波部署：`docs/v4_wave_a_acceptance.md`、`deploy/vm05_deploy_wave_a.sh`

## 一、先講結論（審查重點）

⓪ **第二版：大沈第二關不通過的三點（小秘信 1a2d71e41d6ded0c）都已改，並在 bruno-lab 實測**
　1. **reload 失敗**：`nginx -t` 過但 reload 回非零時，不再因 `set -e` 直接退出。改成：回復備份 → 比對改前檔案 SHA → 重驗 `nginx -t` → 再 reload 一次讓線上回到改前 → 回讀實際路由（本機打自己的 nginx，不經 Cloudflare）與改前比對。相同＝結束碼 **3**（已回復，停，不做 S7）；任何一項對不上＝結束碼 **4**「人工接手」並印出差異。reload 前寫「待確認標記」，成功才刪；標記還在時 preflight 擋下，重跑 nginx／off-nginx 即使檔案相同也一定 reload（修掉「重跑因檔案相同略過 reload」）。
　　 演練（假 reload，nginx -t 是真的）：正向 F1 不生效回 1、F3 生效卻回 1 → rc=3、SHA 與路由同改前、重跑真的 reload；反向 F2（off-nginx）同樣 rc=3；F4 回復後線上卡在新設定 → rc=4、標記留著、preflight 擋；F5 改完檔時腳本被殺 → 重跑照樣 reload。
　2. **ROLLBACK_REL**：新增 `rollback-check --rel <sha12>`（不含 auth.php、r2 以後、verse-tool hold），第三節必跑，不合格就停。同批上時 A 波一律用 r3 的 tar（d10a1c8），不可用登入版 tar。演練：r3 合格、登入版被擋；回退後頁面的登入鈕回到舊站 `/web/login.jsp`、同一個 cookie 看到 A 波版，`/auth/login`、`/auth/callback` 404、`/web/login.jsp` 200。
　3. **session／nonce**：第六節新增「session 與 nonce 的留存與失效」與 `off-sessions`。演練：回退後 session 檔仍在（7 個）；短時間重上，原 cookie **仍是已登入**（預期如此）；`off-sessions` 後同一個 cookie 變訪客。
　4. 大沈要實測桌機／手機：bruno-lab 留了隔離測試入口 **http://192.168.194.22:8097/**（第九節），不碰測試站 8093／80、不碰舊站任何 JSP。

① **登入要疊在 A 波上面**。vm05 現況（1/2 10:1x 唯讀實查）：`/var/www/tb-v4` 不存在、沒有 tbv4 pool、nginx 沒有任何 tbv4 設定，php8.3-fpm 與 DB 帳號 www-data 已在（12/27）。所以 A 波（code＋fpm＋nginx-pre）沒上之前，本文件不能執行。建議放在 **A 波 nginx-pre 驗收通過之後、nginx-live（舊網址開始 301）之前**：那時新目錄只有知道網址的人進得來，登入出錯影響最小。

② **演練抓到：A 波的 pool 會讓登入整個失效**。`vm05_deploy_wave_a.sh` 產的 pool `open_basedir = /var/www/tb-v4/:/tmp/`，而 auth.php 要讀 `/etc/taiwanbible-v4/tbv4_tbt.key`、寫 `/var/lib/tbv4/tbt_nonce`，session 檔也受 open_basedir 管。測試站 v4 跑在預設 pool（沒有 open_basedir），所以 12/27～12/30 全部測試都測不到。
　修法（fd25236）：pool 改成 `open_basedir = /var/www/tb-v4/:/tmp/:/etc/taiwanbible-v4/:/var/lib/tbv4/`，`session.save_path = /var/lib/tbv4/sessions`、`gc_maxlifetime 3600`、`gc_probability 1/100`。
　反證（模擬 vm05，A 波 pool）：`/auth/login` 回 **503「會員登入暫時停用」**，php-fpm log `is_file(): open_basedir restriction in effect. File(/etc/taiwanbible-v4/tbv4_tbt.key)`；換新 pool 後 302、e2e 81/81。
　順帶解掉小雙 12/27 附註（gc_maxlifetime ≥ 1800）：Ubuntu 預設 1440 秒，而且 sessionclean 只清 `/var/lib/php/sessions`；改用自己的目錄後由 PHP gc 清，3600 秒。

③ **演練抓到：換到 9fe490d 之後 `vm05_deploy_wave_a.sh code` 會中止**。9fe490d 在 `tbv4_prod_locations.DRAFT.conf` 加了一行登入的**註解**，裡面有相對路徑的 snippets include 字樣，render 的「沒換乾淨」檢查把註解也算進去 → current 已切換、接著 `❌ render 沒換乾淨` rc=1（之後 nginx-pre 也會同樣中止）。fd25236 改寫那段註解，重跑無錯。

④ 新寫 `deploy/vm05_deploy_login.sh`（寫法照 A 波腳本）：`preflight／keys／dirs／oldsite／nginx／off-nginx／off-oldsite／off-keys／off-sessions／rollback-check／status`。每步先比對現況、相同就不動不 reload；改檔前備份到 `/root/bruno_backups/tbv4_login/<時間>-<動作>-<pid>/`；nginx 一律 `nginx -t` 通過才 reload、失敗自動還原；金鑰只檢查格式與是否相同，**任何輸出都不印金鑰內容**。

⑥ **併入 A 波 r3（d10a1c8，經 r2 2a227df）＋兩個衝突檢查**。A 波 03ee563 的 `location = /m/bible/bibleVerseTool.jsp` 會蓋過正式站 `snippets/tb-sqlinc-1230.conf` 的 regex 503 止血（12/30 SQL 注入，熊哥 sqlinc:1230:block），r2 把 verse-tool 改 hold，並在 `vm05_deploy_wave_a.sh` nginx-live 前跑 `legacy_conflicts()`。本分支原從 03ee563 長出，S7 換 current 後再跑 nginx-live 會把 verse-tool 帶回來、而且沒有檢查 ⇒ 已 merge 2a227df（6e00f05）再 merge r3 d10a1c8（482c6eb，兩次都無衝突）；r3 的衝突檢查照 nginx 斷詞讀設定（單引號、換行大括號、巢狀 include、前綴 location），舊網址 handler 加 `error_page 502 504 = /__tb_old`。
　同一個道理也套到登入：`vm05_deploy_login.sh nginx` 前新增 `auth_conflicts`——把 `/auth/login|callback|logout` 拿去比 site 檔與遞迴 include 的每個 location（regex 用 search、`=` 全等、`^~` 與長度 > 1 的前綴用前綴比對；`location /` 不算），命中就停、什麼都不寫。
　證據：vm05 真實設定唯讀跑一次＝35 個檔 0 筆命中；反證＝假 site 檔注入 regex `^/(auth|member)/`、`^~ /`、`= /auth/login`、`/au` 四種全部擋下（rc=1），只有 `location /` 與擋副檔名 regex 的對照組 rc=0（`test_auth_conflicts.txt`）。

⑤ 上線不碰：SSO／authToken／loginapi 的金鑰與設定、愛諾園 `loveuno_tbt.key`、舊站既有 JSP、資料庫（www-data 權限不變，v4 不讀 Member）。舊站只**新增**一支 `web/v4sso.jsp`，不改 include，所以不會有 12/8 footer 那種全站重新編譯。

## 二、誰、什麼時段

| 項目 | 內容 |
|---|---|
| 執行 | 小布主工作階段（vm05 維運），照本文件逐步貼指令，每步看回讀結果才做下一步 |
| 核可 | 兩審（小雙、大沈）通過本文件 → 熊哥按上線時段按鈕 |
| 時段 | 熊哥選。建議**平日 10:00–11:00**：非夜間、小薇在線可接著做正式站驗收；避開 03:30 DB 備份、05:00 備份拉取。預估 40 分鐘（上線 10 分、自動驗收 5 分、小薇驗收 20 分、收尾 5 分） |
| 前置 | A 波 **r3（d10a1c8，1/6 上線）** code＋fpm＋nginx-pre 已上且驗收通過（另案，熊哥按鈕）；或與本文件同一批上（先跑 A 波文件到 nginx-pre 驗收，再接本文件 S1） |
| 事前通知 | 前一天寄小秘時段（流量可忽略：tar 約 100 KB） |
| 驗收 | ①小布外部自動驗收（匿名、第五節 A）②小薇正式站瀏覽器驗收（第五節 B，要正式站帳號） |
| 還原決定 | 第六節判準任一成立，小布當場還原（可還原的 nginx／檔案動作），事後一句話報熊哥 |

## 三、上線前核對（T-0，唯讀）

```bash
ssh vm05
date '+%F %T'
# 3-1 版本與檔案
scp ~/agent-work/lanes/v4deploy_0102/tbv4-89c4089a3cf1.tar.gz vm05:     # 在本機跑
sha256sum ~/tbv4-89c4089a3cf1.tar.gz        # 必須 c2f05878871a8c46f136af7be3c2f35c73f981aa4ade6e144c418b83da37ad3a
rm -rf ~/tbv4-deploy-89c408 && mkdir ~/tbv4-deploy-89c408 && tar -xzf ~/tbv4-89c4089a3cf1.tar.gz -C ~/tbv4-deploy-89c408
D=~/tbv4-deploy-89c408/deploy
sha256sum $D/oldsite/web/v4sso.jsp          # 必須 260972b38250938eb7644bee6c716e45a9d269fcc95055a2da25ced84217bb26
# 3-2 服務與現況
systemctl is-active nginx tomcat10 mariadb php8.3-fpm            # 四個 active
sudo nginx -t
sudo sha256sum /etc/nginx/sites-enabled/taiwanbible.com          # 記下來（改前）
sudo nginx -T 2>/dev/null | grep "^# configuration file" | grep -c taiwanbible.com   # 1
sudo bash $D/vm05_deploy_wave_a.sh status                        # A 波：current、pool、nginx-pre 都在
sudo cat /var/www/tb-v4/current/.tbv4_commit                     # 記下來＝ROLLBACK_REL（取前 12 碼，應是 d10a1c81074c）
sudo bash $D/vm05_deploy_login.sh rollback-check --rel <ROLLBACK_REL>   # 🔴 必須「合格」：不含 auth.php、r2 以後、verse-tool hold；不合格就停
sudo grep -c "legacy_conflicts" /var/www/tb-v4/current/deploy/vm05_deploy_wave_a.sh   # ≥1＝A 波是 r2 以後（應為 r3 d10a1c8）；0＝還是 03ee563，停
sudo grep -P "^verse-tool\t" /var/www/tb-v4/current/docs/redirects.tsv | cut -f3        # hold
sudo tail -3 /var/www/tb-v4/.release_history
sudo bash $D/vm05_deploy_login.sh status                         # 金鑰 none、目錄無、v4sso.jsp 無、nginx 登入段無
ls -l /home2/ubuntu/taiwanbible/ROOT/web/v4sso.jsp 2>&1          # No such file
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/chapter/JHN/3   # 200（A 波已上）
curl -s -o /dev/null -w '%{http_code}\n' "https://taiwanbible.com/auth/login"     # 404（舊站）
```

寫下：改前 site sha256、`ROLLBACK_REL`（上線前的 A 波版本前 12 碼）。任何一項不符就停，不要往下做。

🔴 **同批上 A 波時**：A 波那幾步（A 波文件的 code／fpm／nginx-pre）一律用 **r3 的 tar（`tbv4-d10a1c81074c.tar.gz`，sha256 `b2866ccf3ec7c2cae88683186dbee0891940700e5aa2d421e5578f0e72902304`）**，不可以直接用本文件的登入版 tar——否則 current 一開始就是登入版，`ROLLBACK_REL` 會記成登入版，「切回上線前」仍有登入鈕。A 波驗收後 current＝d10a1c81074c，`rollback-check` 合格才接本文件 S1。releases 裡沒有不含 auth.php 的 r3 就停，不要往下做。

## 四、上線步驟（每步都有回讀）

以下 `D=~/tbv4-deploy-89c408/deploy`、`L="sudo bash $D/vm05_deploy_login.sh"`、`W="sudo bash $D/vm05_deploy_wave_a.sh"`。

**S1 pool 換成含登入設定的版本**（A 波腳本的 fpm，可重複）
```bash
$W fpm --dry-run
$W fpm
sudo grep -nE 'open_basedir|session\.' /etc/php/8.3/fpm/pool.d/tbv4.conf   # open_basedir 含 /etc/taiwanbible-v4/ 與 /var/lib/tbv4/；session.save_path /var/lib/tbv4/sessions
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/chapter/JHN/3        # 仍 200
```

**S2 preflight**（唯讀；要全 ✅）
```bash
$L preflight
```

**S3 金鑰**（產生一把，寫兩份；不印內容）
```bash
$L keys --dry-run
$L keys
$L status | grep 金鑰       # pair（舊站 root:tomcat 640、格式對；v4 root:www-data 640、格式對；與愛諾園不同）
```

**S4 目錄**
```bash
$L dirs
$L status | grep 目錄       # /var/lib/tbv4、tbt_nonce、sessions 都是 www-data:www-data 700
```

**S5 舊站 v4sso.jsp**
```bash
$L oldsite --src $D/oldsite/web/v4sso.jsp --sha256 260972b38250938eb7644bee6c716e45a9d269fcc95055a2da25ced84217bb26
curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' https://taiwanbible.com/web/v4sso.jsp   # 302 …/chapter/（第一次會編譯，可能 1～3 秒）
sudo grep -c 'v4sso' /var/log/tomcat10/catalina.$(date +%F).log; sudo tail -3000 /var/log/tomcat10/catalina.out | grep -c 'v4sso'   # 只數，應 0；有的話只看例外類別名，不印整段（可能含連線字串）
```
這支沒帶 st 時不查資料庫、只轉回 /chapter/，所以用它驗「正式站 Java 17 編譯得過」。

**S6 nginx 三條 /auth/ 網址**（此時 current 還是 A 波版，/auth/* 先回 404，使用者頁面上還沒有登入鈕）
```bash
$L nginx --dry-run
$L nginx                     # 先跑 /auth 衝突檢查（印「/auth 路徑衝突檢查：檢查 N 個檔、0 筆命中」，命中就停、什麼都沒寫）；nginx -t 過才 reload；失敗自動還原
sudo nginx -T 2>/dev/null | grep -c 'tbv4-auth managed by'     # 1
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/auth/login   # 404（auth.php 還不在 current）
echo rc=$?   # 看上一個 $L nginx 的結束碼（見下表）
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/chapter/JHN/3  # 200
```

`$L nginx`（與還原用的 `$L off-nginx`）的結束碼，**不是 0 就不做 S7**：

| rc | 意思 | 接著做 |
|---|---|---|
| 0 | 改好、reload 成功，印出改後實際路由 | 往下 |
| 1 | 衝突檢查命中／nginx -t 失敗（已自動還原、沒 reload）／其他錯 | 停，看訊息 |
| 3 | nginx -t 過但 reload 失敗；**已回復改前檔案，SHA 與實際路由都與改前相同** | 停，不做 S7；查 `systemctl status nginx`、`/var/log/nginx/error.log`，修好後從 S6 重跑 |
| 4 | **人工接手**：回復後 SHA、nginx -t 或實際路由有一項對不上（印出差異）；待確認標記留在 `/root/bruno_backups/tbv4_login/.nginx_pending` | 停，不跑其他步驟；主工作階段人工看線上 nginx 與檔案；reload 修好後重跑 `$L nginx`（要上）或 `$L off-nginx`（要退），標記在時兩者都會強制 reload 並回讀 |

**S7 v4 程式換到 89c4089**（這一刻起頁面出現登入鈕）
```bash
$W code --tar ~/tbv4-89c4089a3cf1.tar.gz --commit 89c4089a3cf1e05d89163a4582d12a2a6ad0dc69 --sha256 c2f05878871a8c46f136af7be3c2f35c73f981aa4ade6e144c418b83da37ad3a
# php8.3 -l 全過才切換；會印「新版本的 nginx 片段與線上不同，請再跑一次 nginx-pre」（A 波片段註解有改，演練也是），照做：
$W nginx-pre
curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' "https://taiwanbible.com/auth/login?next=/chapter/JHN/3"   # 302 …/web/v4sso.jsp?st=<32 個十六進位>&next=%2Fchapter%2FJHN%2F3
```
S6→S7 之間不要隔超過 5 分鐘。若 A 波上線時用的 release 已經含登入程式（89c4089 或之後），S7 會顯示「已放好」不切換，S6 之後 /auth/login 就直接是 302。

**S8 驗收**：第五節 A 全過 → 請小薇做第五節 B。

**S9 收尾**
- 主機操作紀錄一步一列（S1～S7，含備份目錄路徑）；DD-code `.history`。
- 正式站 nginx 有改：把 `snippets/tbv4_auth.conf`、`tbv4_auth_locations.conf` 與 site 檔補回 TaiwanBible_OLD 的 `deploy/nginx/`（推新分支，主工作階段合併）。
- 舊站多一支檔：照 12/03 規則版本號加一（`web/include/tbVersion.jsp`，正式站與 bruno-lab 一起改），release notes＋Discord 草稿等小薇正式站驗收通過後推熊哥。
- 刪 `~/tbv4-89c4089a3cf1.tar.gz`、`~/tbv4-deploy-89c408`。

## 五、外部驗收項目

**A. 小布自動驗收（匿名，從本機打 https://taiwanbible.com ）**

| # | 請求 | 預期 |
|---|---|---|
| A1 | GET /chapter/JHN/3、/verse/JHN/3/16、/daily/ | 200；頁面有「登入」連結指向 `/auth/login?next=…` |
| A2 | GET /auth/login?next=/chapter/JHN/3 | 302 → `/web/v4sso.jsp?st=<32hex>&next=%2Fchapter%2FJHN%2F3`；Set-Cookie `tbv4_st=…; Max-Age=600; path=/auth/; HttpOnly; Secure; SameSite=Lax`；Cache-Control no-store；沒有 X-Powered-By |
| A3 | 帶 A2 的 cookie 跟到 /web/v4sso.jsp（未登入） | 302 → `/web/login.jsp?backurl=/web/v4sso.jsp&p1=st&v1=<同一個 st>` |
| A4 | GET /auth/login?next=https://evil.example/ | 302，next 被換成 /chapter/（白名單外不跟） |
| A5 | POST /auth/callback tbt=x（無 cookie） | 400「登入沒有完成」頁 |
| A6 | GET /auth/callback、GET /auth/logout | 405 |
| A7 | POST /auth/logout（無 CSRF） | 403 |
| A8 | GET /auth/other | 404（舊站，與上線前相同） |
| A9 | GET /web/v4sso.jsp（無參數） | 302 → /chapter/ |
| A10 | /auth/* 三條的 cf-cache-status | 不是 HIT |
| A11 | 首頁、/web/login.jsp、/web/bible/readChapter.jsp?… 各一 | 與上線前相同狀態碼 |
| A12 | vm05：`sudo tail -50 /var/log/php8.3-fpm.log \| grep -c -E 'open_basedir\|session'` | 0 |

**B. 小薇正式站瀏覽器驗收（桌機 1280×800、手機 390×844 各一輪；需要一個正式站帳號）**

1. /chapter/JHN/3 按登入 → 舊站登入頁 → 登入 → 回到 /chapter/JHN/3、顯示名字。
2. 舊站已登入時，v4 按登入免輸入密碼直接回原頁。
3. 登出：v4 與舊站都登出，再按登入要密碼（正式站 logout.jsp 與測試站差 2 行，要實測）。
4. 兩個視窗 A=/chapter/JHN/3、B=/daily/ 各按登入後依序送出，各回自己的頁。
5. 重新整理後仍登入；開發者工具看 TBV4SESS 有 Secure、HttpOnly、SameSite=Lax。
⚠️ 帳號：測試站的 v4sso_t1 在正式站不存在。用小薇自己的正式站帳號；沒有的話要不要在正式站建一個測試帳號（寫入正式站 Member）由熊哥決定，不在本文件自動做。

## 六、還原

**判準（任一成立就還原）**：A1 任何一頁非 200；/auth/login 5xx；A11 與上線前不同；Tomcat 出現 v4sso 例外；php-fpm log 出現 open_basedir／session 警告；小薇 B1～B3 任一失敗且當場查不出是帳號問題。

**R0 先判斷現在是哪一版**
```bash
$L status                                       # current、含 auth.php、金鑰、目錄、v4sso.jsp、nginx 登入段
sudo cat /var/www/tb-v4/current/.tbv4_commit    # 89c4089… ＝登入版；ROLLBACK_REL ＝上線前（應是 r3 d10a1c81074c）
sudo tail -3 /var/www/tb-v4/.release_history
sudo nginx -T 2>/dev/null | grep -c 'tbv4-auth managed by'
```

**第 1 層：關掉登入、保留 A 波**（一般情況做到這層就好）
```bash
$L rollback-check --rel <ROLLBACK_REL>   # 合格才往下（上線前已驗過，這裡再確認一次沒被清掉）
$W switch-release <ROLLBACK_REL>     # 先換程式：登入鈕消失。會提示 nginx 片段不同，再跑一次 $W nginx-pre（只差註解）
curl -s https://taiwanbible.com/chapter/JHN/3 | grep -c '/auth/login'     # 0（登入鈕消失）
curl -s https://taiwanbible.com/chapter/JHN/3 | grep -c '/web/login.jsp'  # ≥1（回到舊站登入鈕）
$L off-nginx; echo rc=$?             # 再拿掉 /auth/ 三條：/auth/* 回到舊站；rc 不是 0 照第四節 S6 那張表
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/auth/login     # 404（舊站）
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/auth/callback  # 404（舊站）
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/web/login.jsp  # 200（舊站登入頁照舊）
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/chapter/JHN/3  # 200
sudo sha256sum /etc/nginx/sites-enabled/taiwanbible.com   # 應等於第三節記下的改前值（中間沒有別人改 site 檔的話）
```
**session 與 nonce 的留存與失效**（還原後不會自己消失，見下表；要不要清看還原原因）

| 東西 | 放哪裡 | 多久失效 | 還原後 |
|---|---|---|---|
| v4 session（cookie `TBV4SESS`，瀏覽器關掉就沒） | `/var/lib/tbv4/sessions/sess_<id>` | 閒置 30 分或登入滿 12 小時（auth.php 判定）；檔案由 PHP gc 清（gc_maxlifetime 3600 秒、每次請求 1/100 機率，要有人開 v4 頁才會觸發） | A 波版不讀它，檔案留著。**短時間內重上登入，原 cookie 仍是已登入**（演練 S 段：回退 → 重上 → 同一個 cookie 仍登入） |
| state cookie `tbv4_st` | 只在瀏覽器（path=/auth/） | 10 分鐘 | 不用管 |
| 一次性 nonce | `/var/lib/tbv4/tbt_nonce/<32 個十六進位>`（空檔，只有檔名） | token 60 秒內有效；檔案至少留 300 秒擋重放，之後每 20 次登入順手清 | 沒人登入就不會被清；`off-sessions` 清 5 分鐘以前的，5 分鐘內的留著（刪了等於讓 60 秒內的 token 可以重放） |

- 因**安全問題**還原（懷疑 session 或金鑰外流、登入判錯人）：第 1 層之後**一定做** `$L off-sessions`，需要時再做第 3 層 off-keys。
- 因**功能問題**還原（頁面壞、5xx）：可以不清；重上時已登入的人維持登入。
- 驗收與預期：`$L off-sessions` 後 `$L status` 的 session 檔＝0；之後用還原前的 cookie 開 v4 頁＝訪客（演練 S 段驗過）。金鑰重產不會讓既有 session 失效（session 不靠金鑰），要踢人只能 off-sessions。

**第 1.5 層：讓已登入的人全部失效**（安全問題必做）
```bash
$L off-sessions --dry-run            # 印會刪幾個 session、幾個舊 nonce
$L off-sessions
$L status | grep 'session 檔'         # 0 個
```

**第 2 層：再移走舊站 v4sso.jsp**
```bash
$L off-oldsite                       # 移到備份目錄不刪
curl -s -o /dev/null -w '%{http_code}\n' https://taiwanbible.com/web/v4sso.jsp  # 404
```

**第 3 層：懷疑金鑰外流才做**
```bash
$L off-keys                          # 兩份移到備份目錄（root 700）；之後要重上就重跑 keys 產新的一把
```

pool 與目錄不用還原：新 pool 設定對 A 波無害；目錄裡的 session／nonce 檔照上表處理（不是空的）。要連 A 波一起撤，用 `deploy/vm05_rollback_wave_a.sh`（A 波文件，不在本文件範圍）。
每一步腳本都印出備份目錄；要逐檔復原時看該目錄的 MANIFEST（existed＝有原檔、absent＝原本不存在）。

## 七、演練（bruno-lab 2027-01-02 10:17～10:21，已拆除）

模擬 vm05：`127.0.0.1:8095` 一個 server（location / 轉測試站 Tomcat）、程式放 `/opt/tbv4loginsim/www`、獨立 pool `tbv4loginsim`（php8.5）；兩支腳本都用 `--env-file` 指到模擬路徑，其餘與正式站同一份。金鑰、nonce 用測試站現有路徑（Tomcat 讀的是那把）。

| 階段 | 做了什麼 | 結果 |
|---|---|---|
| W | A 波 03ee563：code、fpm、nginx-pre | /chapter/ /daily/ 200、/auth/login 404 |
| L0 | login preflight（A 波 pool） | ❌ pool 不含登入設定 → 擋下 |
| L1–L4 | keys（已在→不動）、dirs（建 sessions）、oldsite、nginx；各跑兩次 | 第二次全部「沒有變更」；current 還是 A 波時 /auth/login 404 |
| L5 反證 | 先換 code、pool 仍是 A 波版 | /auth/login **503 暫時停用**＋open_basedir 警告；另抓到 render 中止（第一節③） |
| L6 | fpm 換新 pool | /auth/login 302 |
| L2 | 修 render 後 fd25236 重跑 code→nginx-pre→fpm→login 全部 | 全部無錯或無變更；preflight 全過；A2／A5～A8 對應項全符合 |
| e2e | `tests/auth_e2e.py` 改打 8095 全套 | **81／81**；session 檔落在 /var/lib/tbv4/sessions |
| R1 | 故意壞掉的 nginx 範本 | nginx -t 失敗 → 自動還原 3 個檔、沒有 reload、site sha 不變 |
| R2–R4 | switch-release 03ee563 → off-nginx → off-oldsite；各跑兩次 | /auth/* 404、/chapter/ 200；**site 檔與登入上線前逐位元組相同** |
| R5 | keys（模擬路徑）產生→再跑→刪一份→off-keys | 產生成功、第二次不動、只剩一份時拒絕覆蓋、off-keys 後 none |
| 拆除 | wave uninstall --purge-code、刪模擬 site 與 sessions | 8095 不再監聽；測試站 8093 照常（/chapter/ 200、/auth/login 302） |

原始輸出：`sim/phaseW.txt`、`phaseL.txt`、`phaseL2.txt`、`phaseR.txt`、`teardown.txt`。

**第二版 89c4089 重跑整套（2027-01-03 00:1x～00:2x，bruno-lab，模擬都已拆除）**：
- A 波模擬 run_sim.sh（A＝89c4089、B＝d10a1c8）：**71／71**（`test_sim_wave_89c4089.txt`）。
- 登入上線＋還原全流程 `tests/deploy_sim/login_sim/login_sim.sh`：**133／133**，其中 e2e **81／81**（`test_sim_login_89c4089.txt`）。第一版的 84 項之外新增：rollback-check 正反、reload 故障 F1～F5（假 reload、nginx -t 真跑；每項比對改前 SHA、實際回應、重跑結果）、回退後登入鈕與舊路由回讀、session 留存／短時間重上仍登入／off-sessions 後變訪客、S7 後登入鈕出現。
- 第一輪 127／133（`test_sim_login_89c4089_run1.txt`）：6 個 FAIL 都在 F4，原因在**我的假 reload**：`systemctl reload nginx` 只送訊號就回，master 還沒讀新設定，腳本已經把檔案回復，於是「第一次生效」根本沒生效、F4 要的情境沒造出來（部署腳本判 rc=3 是對的）。假 reload 加 2 秒等待後重跑全過。
- 隔離測試入口 8097 架好後，e2e 改打 `http://192.168.194.22:8097`：**81／81**；從另一台內網機器（小布本機）打得到。

**第一版 482c6eb 併入 r3 之後重跑整套（2027-01-02 23:3x，bruno-lab，兩套都已拆除）**：
- A 波模擬 `tests/deploy_sim/run_sim.sh`（A＝482c6eb、B＝d10a1c8）：**71／71**（`test_sim_wave_482c6eb.txt`）。
- 登入上線＋還原全流程 `sim/login_sim.sh`（A 波 d10a1c8 nginx-pre → S1～S7 482c6eb → 驗收 → e2e → A 波 nginx-live → 還原三層 → 拆除）：**84／84**，其中 e2e **81／81**（`test_sim_login_482c6eb.txt`）。涵蓋：L0 舊 pool 擋下、S6 注入衝突 regex 時停下且不寫檔、R1 壞範本自動還原、每步重跑無變更、nginx-live 後 /auth/login 仍 302 與舊網址 301、off-nginx 與 uninstall 後 site 檔逐位元組回到原樣、金鑰產生／只剩一份拒絕／off-keys。
- 第一輪 83／84：唯一 FAIL 是我寫的檢查把早上 L5 反證留下的 php-fpm 警告算進去（假紅燈），改成只看本輪新增的 log 後重跑全過。
- 另 51959b8 時做過：單元 93／93、19／19、lint 0 失敗（`test_unit_merged.txt`）；`auth_conflicts` 對 vm05 真實設定 35 檔 0 命中＋注入反證（`test_auth_conflicts.txt`）。

## 八、沒演練到／已知限制

1. **PHP 8.3 沒實跑**（測試站只有 8.5）：S7 的 code 步驟會用正式站 php8.3 跑 `php -l`，有錯不切換。已 grep 過 v4/ 沒有 8.4 以後的函式與語法。
2. **v4sso.jsp 沒在 Java 17 編譯過**（測試站 Java 21）：S5 用無參數 GET 驗編譯；失敗就第 2 層還原（只影響這支新檔）。
3. **https／Secure cookie、Cloudflare**：模擬是 http；Secure 由單元測試與 A2 驗；Cloudflare 對 POST /auth/callback 的 WAF 行為只能上線後由 B1 驗。
4. 正式站 `logout.jsp` 與測試站不同（95／93 行，沒看內容），靠 B3 驗。
5. 正式站舊站的 `dbLoader.jsp`、`authToken.jsp` 與測試站不同（設定值），v4sso.jsp 用到的 `loggedIn`、`rsp`、`username`、`tbCookieLogin` 在正式站都有（只 grep 函式名）；`login.jsp`、`login_check.jsp`、`util.jsp` 兩邊 sha 相同。
6. 正式站帳號測試需要正式站帳號（第五節 B 的 ⚠️）。
7. `login_check.jsp` 的 backurl 開放轉址（sqli38）仍在正式站，本流程不依賴它（回跳寫死 /web/v4sso.jsp），是既有問題。
8. 模擬環境的舊站是測試站 Tomcat（Java 21）與 php8.5，模擬 vm05 的只有 nginx 設定結構與部署腳本行為。

## 九、隔離測試入口（給審查者桌機／手機實測，bruno-lab）

- 網址：**http://192.168.194.22:8097/chapter/JHN/3**（只聽 bruno-lab 內網位址 192.168.194.22 的 8097 埠；要在同一個內網，手機接內網 Wi-Fi）
- 內容：用同一支正式站部署腳本架的 89c4089（A 波 nginx-pre＋登入三條 /auth），`/` 轉測試站舊站 Tomcat（同 taiwanbible.ps194.net 那份程式與測試資料庫）。入口是 http，所以 nginx 在這個入口拿掉舊站 cookie 的 Secure、把舊站的絕對轉址改回本入口；正式站是 https，沒有這兩處改寫。
- 帳號：測試站帳號（例如 v4sso_t1），密碼不寫信，請主工作階段另外給。
- 不碰：測試站 8093／80 的 nginx 與程式、舊站 Tomcat 的任何 JSP（含小薇驗收中的五支）、測試站金鑰（只讀）。session 檔與測試站共用 `/var/lib/tbv4/sessions`。
- 可以測：登入（v4 → 舊站登入頁 → 回原頁）、登入後名字與登出鈕、登出（一併登出舊站）、兩個分頁同時登入、閒置、手機版面。
- 架設／拆除：`sudo bash /opt/tbv4review/review_entry.sh up|status|down`（repo `tests/deploy_sim/review_entry/`）。審完通知小布拆。
