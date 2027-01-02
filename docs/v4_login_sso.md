# v4 會員登入第一版（乙：舊站當登入入口）

- 票：1221671980614421（研究）、母票 1221672383170955；熊哥 2026-12-26 18:58 按 `v4login:yi`
- 作者：小布 2026-12-27。狀態：**bruno-lab 測試站可運作，待兩審（一位非 Claude）＋小薇，正式站未動**
- 研究與方案比較：DD-code `TaiwanBible.com.tw/docs/v4_login_research.md`

## 一、流程

```
v4 頁「登入」 → GET /auth/login?next=/chapter/JHN/3                      （v4 auth.php）
   產生 state（16 bytes 亂數），【加進】tbv4_st（點分隔的進行中 state 清單，每筆是 state-按登入的秒數、最多 5 個、各自 10 分鐘；Path=/auth/、HttpOnly、SameSite=Lax、cookie 到期＝最晚那筆的截止時間）
→ 302 /web/v4sso.jsp?st=<state>&next=%2Fchapter%2FJHN%2F3                  （舊站，新檔）
   st→next 存進舊站 session 的對照表 tbV4Pend（以 st 為鍵、每筆 30 分鐘、最多 5 筆；比 v4 cookie 長，逾時時仍簽得出帶原頁的 token，由 v4 判 state 失敗）；
   沒登入 → 先試記住我（tbtk）→ 再不行 302 /web/login.jsp?backurl=/web/v4sso.jsp&p1=st&v1=<state>（login_check 既有的 p1/v1，登入後回 /web/v4sso.jsp?st=<state>）
   找不到 st 的對照（超過 30 分鐘、被擠出前 5 筆、舊站 session 換了）：不簽，自動送 POST err=pending 到 /auth/callback → 「登入沒有完成」頁
   舊站 login() 照舊處理：帳號或 Email、Skip 表、bcrypt、Status、每日點數、specialLog
→ 已登入：查 Member 的 Username、Name、Status（Status≠0 不簽），簽 token，回一頁【自動送出的 POST 表單】
→ POST /auth/callback  tbt=<token>                                         （v4 auth.php）
   挑 state：token 宣稱的 s 在 cookie 清單裡才拿它去驗（否則用空字串＝必定 state 失敗）；用到的那個從清單拿掉，其他留著
   驗：格式 → HMAC → v=1 → aud=tbv4 → 時效 60 秒（允許快 5 秒）→ state 相等 → 帳號／顯示名 → 回跳白名單 → nonce 一次性
   失敗頁「再登入一次」帶 token 裡的回跳頁（過白名單），不是一律 /chapter/
   通過：換新 session id → 寫會員資料 → 寫回並讀回確認（TBV4SESS：HttpOnly、SameSite=Lax、正式站 Secure、閒置 30 分、最長 12 小時）
   　　　換 id 或寫回任一步失敗：清掉會員資料、回 503「請重新登入」，不回跳（12/30 依大沈二審補）
   　　　寫回後讀回確認失敗：用同一個 id 刪掉儲存端那筆並再讀一次確認、送過期的 TBV4SESS（Max-Age=0），再回 503（12/30 依大沈三審補，`tb_session_revoke()`）
→ 303 回原頁（登入後的頁面 Cache-Control: private、Vary: Cookie）

登出：POST /auth/logout（CSRF token）→ 清 v4 session → 303 /web/logout.jsp（一併登出舊站；舊站 logout 也會清掉 path=/ 的 cookie）
```

## 二、token（照 loveuno.jsp 的 TBT v1）

`b64url(payload) . b64url(HMAC-SHA256(key, b64url(payload)))`，無補位。payload：

| 鍵 | 內容 |
|---|---|
| v | 1 |
| aud | `tbv4`（愛諾園是 `loveuno`，同格式但金鑰不同，互相驗不過） |
| u | 舊站帳號（1～64 字、無控制字元、頭尾無空白） |
| nm | 顯示名（Member.Name，去控制字元、最多 40 字；v4 頁面只顯示這個） |
| s | state（32 個十六進位字，要在瀏覽器 tbv4_st cookie 的清單裡） |
| x | 回跳路徑（只能 `/chapter/`、`/verse/`、`/daily/` 開頭的站內路徑；v4 驗時再擋一次） |
| t | 簽發秒 |
| n | nonce（32 個十六進位字，v4 端 O_EXCL 建檔，用過就不能再用） |

**不帶 Email、不帶任何密碼欄。** token 走 POST body，不進網址、nginx log、瀏覽紀錄。

## 三、金鑰（v4 專用的一把）

- 舊站 `/etc/taiwanbible/tbv4_tbt.key`（root:tomcat 640）、v4 `/etc/taiwanbible-v4/tbv4_tbt.key`（root:www-data 640），內容相同，64 個十六進位字。
- 舊站也可用環境變數 `TBV4_TBT_KEY`；v4 可用 `TBV4_TBT_KEY_FILE` 指定檔案。沒有或格式不對＝登入功能關閉（v4 回「暫時停用」，舊站不簽）。
- **與愛諾園 `loveuno_tbt.key`、台灣聖經網 SSO（ES256，12/27 23:00 換鑰）、記住我 tbtk 都不同**：換 SSO 金鑰不影響 v4 登入，反之亦然。bruno-lab 已實查與愛諾園那把不同。
- 換鑰匙：兩份同時換（同一個指令寫兩個檔）；換的瞬間只有「正在登入那 60 秒內」的人要再按一次，已登入的 v4 session 不受影響。
- nonce 目錄 `/var/lib/tbv4/tbt_nonce`（www-data 700），每 20 次登入清一次 300 秒前的檔。目錄不存在或不能寫＝登入失敗（不會讓 token 可重複用）。

## 四、v4 端的資料庫

v4 **不讀 Member、不讀不寫任何密碼欄**，DB 帳號維持 www-data 只有 8 張經文表 SELECT（正式站 12/27 06:3x 已建）。會員資料只有 token 帶來的帳號與顯示名。點數、頭像第一版不顯示（要的話另案由舊站簽進 token 或另開唯讀 API）。

## 五、測試（bruno-lab 2026-12-27 實跑）

| 測試 | 結果 |
|---|---|
| `php tests/run_auth_unit.php`（簽章竄改、別把金鑰、過期、未來時間、state、帳號／顯示名、回跳白名單 18 例、重放、nonce 路徑、金鑰檔、Secure） | 61／61 |
| `sudo cat /etc/taiwanbible-lab/test_account_v4sso \| python3 tests/auth_e2e.py`（真的走舊站登入 → v4，含重放、竄改、state、過期 62 秒、回跳外站、Status=-2、登出 CSRF） | 49／49 |
| 既有：layout 19、legacy 93、HTTP 整合 2,283（tests/http_legacy.sh 含擴充抽樣） | 全過 |
| 12/30 補（大沈二審）：`php tests/run_auth_unit.php` 新增 19 項——到期邊界 1799／1800／1801 秒與 43199／43200／43201 秒、缺欄位、注入換 id 失敗與寫回失敗、callback 接線 | 80／80 |
| 12/30 補：`php tests/run_auth_session_fail.php`——真的跑 /auth/callback，用自訂 session handler 讓 PHP 內建的換 id 與寫回真的失敗，驗 503、不回跳、儲存端沒有會員資料（拿 c597fa1 舊版跑：6 項失敗） | 12／12 |
| 12/30 補（大沈三審）：`php tests/run_auth_session_revoke.php`——用 `php -S` 起真的 HTTP 伺服器＋假儲存端（寫入成功、讀回暫時失敗、之後恢復），驗 503、沒有 Location、Set-Cookie 撤掉 TBV4SESS、儲存端那筆已刪、下一次帶同一個 cookie 是訪客；對照組（不注入）驗 303 且下一次是登入狀態（拿 de34c24 舊版跑：4 項失敗） | 10／10 |
| 12/30 重跑：e2e、layout、legacy、HTTP 整合 | 49／49、19、93、2,283 全過 |
| 12/30 補（小薇驗收第 5 點：同一瀏覽器兩個視窗各按登入，後按的蓋掉先按的，A 被帶到 B 的頁）：unit 新增 state 清單、未驗簽讀 s／x、交錯 A／B、接線靜態檢查 17 項；e2e 新增兩個視窗 AB／BA 兩種送出順序各 11 項、對不上的 state 與 err=pending 失敗頁 5 項 | unit 97／97、e2e 76／76、session_fail 12、session_revoke 11、layout 19、legacy 93、HTTP 83＋擴充 2,229 全過 |
| 12/30 補（大沈審 1fa16c3：完成 B 會把 A 的期限延長；舊站同一個 st 讀取與移除分兩次鎖）：unit 加每筆到期、590／700 秒情境；e2e 加「完成 B 後到期不變」、601／590 秒、同一個 st 同時 8 個請求 × 15 組只簽一張 | unit 103／103、e2e 81／81、session_fail 12、session_revoke 11、layout 19、legacy 93、HTTP 83＋擴充 2,229 全過；拿 1fa16c3 跑新 e2e：完成 B 後到期被延長 7 秒、15 組並發有 2 組簽出兩張，都 FAIL |

測試帳號 `v4sso_t1`（測試站 Member ID 903183，Email .test，密碼隨機只在 root 600 檔）。

## 六、沒測到／要審查特別看的

1. **v4 session 閒置 30 分／最長 12 小時**：12/30 起到期判斷抽成 `tb_session_expired()`，邊界（剛好 1800／43200 秒仍有效、多 1 秒過期）有單元測試；HTTP 層沒有實際等 30 分鐘。
   ⚠️ PHP 8.5 實測：session 儲存端寫入失敗時 `session_write_close()` 只發 warning、仍回 true，所以寫回成功與否改用「讀回同一個 id 比對帳號與 csrf」判斷（`tb_session_write_verified()`）。
2. **正式站 https**：測試站 8093 是 http；Secure cookie 行為靠 `tb_cookie_secure()` 單元測試（正式站 TB_ENV=prod 一律 Secure）。
3. **舊站 `login_check.jsp` 的 backurl 開放轉址（sqli38）正式站還沒上**：本流程回跳寫死 `/web/v4sso.jsp`，不依賴那個修補；但 `/web/login.jsp?backurl=` 本身在正式站仍可被拿去做開放轉址（既有問題，不是這次引入）。
4. 手機版：`/web/login.jsp` 帶 backurl 時不會轉手機版登入頁（與愛諾園同樣行為）。
5. 同一個瀏覽器最多 5 個登入同時進行（第 6 個會擠掉最舊的，那個視窗送出時看到「登入沒有完成」）；每個 state 從自己按登入那刻起 10 分鐘，由 v4 伺服器端檢查，別的視窗按登入或完成登入都不會替它延長（舊站對照表每筆 30 分鐘，只用來記原頁；逾時判定以 v4 為準）。時間寫在使用者自己的 cookie、沒有簽章：改它只能延長自己瀏覽器的 state，state 要擋的是別人塞登入，不靠這個時間。
6. 舊站 session 15 分鐘到期與 v4 session 是分開的：v4 仍登入、舊站已過期是正常的；v4 再按登入時舊站會要求重新登入（或靠 tbtk 自動登入）。
7. 正式站部署步驟與還原：**`docs/v4_login_deploy.md`**（2027-01-02，含 bruno-lab 演練；部署工具 `deploy/vm05_deploy_login.sh`）。原始說明：nginx 加 `^/auth/(login|callback|logout)$` → auth.php（草稿在 `deploy/nginx/prod/tbv4_prod_locations.DRAFT.conf` 註解）、兩份金鑰、nonce 目錄、舊站上傳 `web/v4sso.jsp`（原始檔在本 repo `deploy/oldsite/web/v4sso.jsp`）。
8. 未修（小薇 12/30 附註，與第 5 點不同根因）：v4 登出後落在舊站 `/web/logout.jsp`，舊站登出清掉整個網域的 cookie，測試站切換用的 `tblabv4` 也一起被清（只影響測試站入口，正式站沒有這個 cookie）；登出後停在舊站頁面、沒有回 v4。要不要改成登出後回 v4 頁，另案決定。

## 七、改了哪些檔

- 新增 `v4/inc/auth.php`（驗證與 session）、`v4/auth.php`（/auth/* 入口）、`deploy/oldsite/web/v4sso.jsp`（舊站簽發）、`tests/run_auth_unit.php`、`tests/auth_e2e.py`、本文件
- 修改 `v4/inc/layout.php`（新目錄頁的登入連結帶 next、登入後顯示名字與登出鈕；/v4/ 預覽頁行為不變）、`v4/front.php` 與 `v4/pages/*.php`（`tb_guest()` → `tb_user()`）、`v4/assets/app.css`（登出表單排版，app.css ?v=5）、`deploy/nginx/lab/tbv4-legacy-lab.conf`、`deploy/nginx/prod/tbv4_prod_locations.DRAFT.conf`（只加註解）
