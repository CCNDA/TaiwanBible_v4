#!/usr/bin/env bash
# 在 bruno-lab 用「同一支」deploy/vm05_deploy_wave_a.sh 對模擬 vm05 跑一輪：可重複執行、nginx -t 失敗自動還原、回滾還原。
# 模擬環境全部在 /opt/tbv4sim（程式、snippets、php-fpm 獨立 master、備份）＋ /etc/nginx/sites-enabled/tbv4sim-vm05（實體檔，同 vm05）。
# 只聽 127.0.0.1:$SIM_PORT（預設 8096）；不碰 8093、tb-v4、tb-v4-next、系統 php8.5-fpm（用另起的 php-fpm master，不 reload 系統那個）。
#   sudo bash run_sim.sh <repo 目錄> <tarA> <shaA> <tarB> <shaB>     跑完自動拆掉模擬環境（留 /opt/tbv4sim-logs）
#   sudo bash run_sim.sh teardown
set -uo pipefail
SIM=/opt/tbv4sim
SITE=/etc/nginx/sites-enabled/tbv4sim-vm05
SIM_PORT=${SIM_PORT:-8096}   # r2：8094 已被 bruno-lab store-lab 佔用（0.0.0.0:8094），改 8096
BASE=http://127.0.0.1:$SIM_PORT
OLD=http://127.0.0.1:8080
OLDHOST=taiwanbible.ps194.net
PHPV=8.5

teardown() {
  rm -f "$SITE"
  nginx -t 2>/dev/null && systemctl reload nginx
  [ -x $SIM/fpmctl.sh ] && $SIM/fpmctl.sh stop
  mkdir -p /opt/tbv4sim-logs; cp -a $SIM/backups/deploy.log /opt/tbv4sim-logs/deploy.log.$(date +%H%M%S) 2>/dev/null || true
  rm -rf $SIM
  echo "模擬環境已拆除"
}
[ "${1:-}" = teardown ] && { teardown; exit 0; }
REPO=$1 TARA=$2 SHAA=$3 TARB=$4 SHAB=$5
DEPLOY="bash $REPO/deploy/vm05_deploy_wave_a.sh"
ROLLBACK="bash $REPO/deploy/vm05_rollback_wave_a.sh"
E="--env-file $SIM/env.sh"
pass=0; fail=0
ok() { pass=$((pass+1)); echo "PASS $*"; }
ng() { fail=$((fail+1)); echo "FAIL $*"; }
chk() { local name=$1; shift; if "$@"; then ok "$name"; else ng "$name"; fi; }
code_of() { curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$@"; }
snap() { # 受管檔案的狀態指紋（內容＋存在與否）
  for f in $SITE $SIM/snippets/tbv4sim_{front,legacy_handler,legacy_locations,wave_a}.conf $SIM/fpm/pool.d/tbv4sim.conf; do
    [ -e "$f" ] && echo "$f $(sha256sum < "$f" | cut -c1-16)" || echo "$f absent"
  done; echo "current $(readlink $SIM/www/current 2>/dev/null)"
}
ran_quiet() { grep -q "沒有變更" "$1" || grep -q "已是目標狀態\|已指向\|已放好且內容未變" "$1"; }

# ── 建模擬環境 ─────────────────────────────────────────────
[ -e $SIM ] && { echo "$SIM 已存在，先 teardown"; exit 1; }
ss -ltn | grep -qE "[:.]$SIM_PORT[[:space:]]" && { echo "$SIM_PORT 已被佔用（任何位址）"; exit 1; }
mkdir -p $SIM/{www,snippets,run,backups,fpm/pool.d}
chmod 755 $SIM $SIM/run
cat > $SIM/env.sh <<EOF
TB_ROOT=$SIM/www
PHP_VER=$PHPV
FPM_POOL_FILE=$SIM/fpm/pool.d/tbv4sim.conf
FPM_SOCK=$SIM/run/tbv4sim.sock
FPM_TEST_CMD="php-fpm$PHPV -t -y $SIM/fpm/php-fpm.conf"
FPM_RELOAD_CMD="$SIM/fpmctl.sh reload"
NGINX_SITE=$SITE
SNIPPET_DIR=$SIM/snippets
SNIP_PREFIX=tbv4sim
TB_ENV_VALUE=prod
OLD_HOST=$OLDHOST
BACKUP_ROOT=$SIM/backups
EOF
cat > $SIM/fpm/php-fpm.conf <<EOF
[global]
pid = $SIM/run/fpm.pid
error_log = $SIM/run/fpm.log
include = $SIM/fpm/pool.d/*.conf
EOF
# 常駐的閒置 pool＝模擬 vm05 的 www.conf（拿掉 v4 pool 後 master 仍有 pool）
cat > $SIM/fpm/pool.d/zz-idle.conf <<EOF
[simidle]
user = www-data
group = www-data
listen = $SIM/run/idle.sock
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 1
EOF
cat > $SIM/fpmctl.sh <<EOF
#!/usr/bin/env bash
PID=\$(cat $SIM/run/fpm.pid 2>/dev/null)
case \$1 in
  reload) if [ -n "\$PID" ] && kill -0 "\$PID" 2>/dev/null; then kill -USR2 "\$PID"; else php-fpm$PHPV -y $SIM/fpm/php-fpm.conf; fi ;;
  stop) [ -n "\$PID" ] && kill -QUIT "\$PID" 2>/dev/null; sleep 1 ;;
esac
EOF
chmod 755 $SIM/fpmctl.sh
$SIM/fpmctl.sh reload; sleep 1
# 模擬 vm05 site 檔：結構照 12/26 唯讀實查（server 層 regex location 在 server_name 前、靜態檔 regex、location / 在最後）
cat > $SITE <<EOF
# 模擬 vm05 /etc/nginx/sites-enabled/taiwanbible.com（bruno-lab 部署腳本測試用，測完刪）
server {
    listen 127.0.0.1:$SIM_PORT;
    location ~* "^/web/main/edit2\\.jsp(;|\$)" { return 404; }
    server_name taiwanbible.com;
    set \$bedel "";
    if (\$uri ~* "^/bibleenglish/result\\.jsp(;|\$)") { set \$bedel "a"; }
    if (\$args != "") { set \$bedel "\${bedel}c"; }
    if (\$bedel ~ "^a.") { return 403; }
    location ~* "^/.+\\.(png|jpe?g|gif|webp|svg|ico|bmp|css|js|woff2?|ttf|otf|eot|mp3|mp4|pdf)\$" {
        root $SIM/no-such-root;
        try_files \$uri @tomcat;
    }
    location @tomcat {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $OLDHOST;
    }
    location / {
        proxy_pass http://127.0.0.1:8080/;
        proxy_set_header Host $OLDHOST;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
    }
}
EOF
if nginx -t 2>/dev/null; then systemctl reload nginx; else echo "模擬 site 檔 nginx -t 失敗"; rm -f $SITE; exit 1; fi
sleep 1
ORIG_SHA=$(sha256sum < $SITE)
chk "模擬環境：舊站經 $SIM_PORT 可達（/web/bible/readChapter.jsp）" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 200 ]
chk "模擬環境：部署前 /chapter/JHN/3 不是 200（交給舊站）" [ "$(code_of "$BASE/chapter/JHN/3")" != 200 ]

L=$SIM/run/out.txt
step() { echo "── $*"; "$@" $E > $L 2>&1; local rc=$?; sed 's/^/   /' $L; return $rc; }
# 關鍵步驟失敗就中止並拆除：否則後面的整合測試會把幾千個請求全丟給舊站 Tomcat，
# 舊 JSP 會漏 DB 連線（12/26 第 4 輪實際把測試站 MariaDB 151 條連線吃滿，8093 變 503）
must() { [ "$1" = 0 ] || { ng "$2（中止）"; teardown; exit 1; }; }

# ── 1. code：放 A 版，再跑一次應為無動作 ─────────────────────────
step $DEPLOY code --tar "$TARA" --commit "$SHAA"; must $? "code A"; ok "code A 成功"
S1=$(snap); step $DEPLOY code --tar "$TARA" --commit "$SHAA"
chk "code A 第二次：無變更" ran_quiet $L; chk "code A 第二次：狀態指紋不變" [ "$S1" = "$(snap)" ]
chk "程式擁有者 root、檔 644" [ "$(stat -c '%U %a' $SIM/www/current/v4/front.php)" = "root 644" ]
chk "nginx 片段尚未部署前 preflight 擋下（沒有 socket）" bash -c "! $DEPLOY nginx-pre $E >/dev/null 2>&1"
# ── 2. fpm ─────────────────────────────────────────────────────
step $DEPLOY fpm; must $? "fpm"; ok "fpm 成功"
chk "pool：pm.max_children = 8" grep -qx 'pm.max_children = 8' $SIM/fpm/pool.d/tbv4sim.conf
chk "pool：只聽 unix socket（沒有 TCP listen）" bash -c "! grep -E '^listen *= *[0-9]' $SIM/fpm/pool.d/tbv4sim.conf && [ -S $SIM/run/tbv4sim.sock ]"
S1=$(snap); step $DEPLOY fpm; chk "fpm 第二次：無變更" ran_quiet $L; chk "fpm 第二次：指紋不變" [ "$S1" = "$(snap)" ]
# ── 3. nginx 第一段 ────────────────────────────────────────────
step $DEPLOY nginx-pre; must $? "nginx-pre"; ok "nginx-pre 成功"
S1=$(snap); step $DEPLOY nginx-pre; chk "nginx-pre 第二次：無變更、不 reload" ran_quiet $L; chk "nginx-pre 第二次：指紋不變" [ "$S1" = "$(snap)" ]
chk "site 檔只多一行 include" [ "$(grep -c 'tbv4sim-wave-a managed' $SITE)" = 1 ]
for u in /chapter/JHN/3 /verse/JHN/3/16 /daily/ /chapter/ /assets/app.css; do chk "第一段：$u 200" [ "$(code_of "$BASE$u")" = 200 ]; done
chk "第一段：/assets/ 走 v4（不是靜態 regex→舊站）" bash -c "curl -s $BASE/assets/app.css | cmp -s - $SIM/www/current/v4/assets/app.css"
chk "第一段：/assets/x.php 404" [ "$(code_of "$BASE/assets/front.php")" = 404 ]
chk "第一段：舊網址暫不轉（readChapter 不是 301）" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 200 ]
chk "第一段：沒有 X-Powered-By" bash -c "! curl -sI $BASE/chapter/JHN/3 | grep -qi '^x-powered-by'"
H=$(curl -s -H 'Host: taiwanbible.com' "$BASE/chapter/JHN/3")
chk "正式模式（TB_ENV=prod＋Host taiwanbible.com）：沒有 noindex" bash -c "! grep -q 'noindex' <<<\"\$0\"" "$H"
chk "正式模式：有 GA4 G-D4MDB9RZZM" grep -q 'G-D4MDB9RZZM' <<<"$H"
H=$(curl -s "$BASE/chapter/JHN/3")
chk "測試模式（Host 不是正式網域）：有 noindex、沒有 GA4" bash -c "grep -q 'name=\"robots\" content=\"noindex\"' <<<\"\$0\" && ! grep -q 'G-D4MDB9RZZM' <<<\"\$0\"" "$H"
awk -F'\t' 'BEGIN{OFS="\t"} /^#|^method/ {print; next} $3 ~ /^301 / {$3="old"} {print}' "$REPO/tests/legacy_cases.tsv" > $SIM/run/pre_cases.tsv
QUIET=1 NO_V4=1 bash "$REPO/tests/http_legacy.sh" $BASE $OLD $SIM/run/pre_cases.tsv > $SIM/run/http_pre.txt 2>&1
# 第一段的固定項目照樣要過；53 組舊網址全部應等同舊站
chk "第一段：53 組舊網址全等同舊站＋新目錄固定項目（http_legacy.sh 全過）" grep -q '失敗 0$' $SIM/run/http_pre.txt; tail -1 $SIM/run/http_pre.txt
bash "$REPO/tests/prod_acceptance.sh" pre $BASE --host taiwanbible.com > $SIM/run/acc_pre.txt 2>&1
chk "上線驗收清單（第一段，正式模式 Host）全過" grep -q '失敗 0$' $SIM/run/acc_pre.txt; tail -1 $SIM/run/acc_pre.txt; grep '^FAIL' $SIM/run/acc_pre.txt
# ── 4. nginx 第二段 ────────────────────────────────────────────
step $DEPLOY nginx-live; must $? "nginx-live"; ok "nginx-live 成功"
S1=$(snap); step $DEPLOY nginx-live; chk "nginx-live 第二次：無變更" ran_quiet $L; chk "nginx-live 第二次：指紋不變" [ "$S1" = "$(snap)" ]
QUIET=1 NO_V4=1 bash "$REPO/tests/http_legacy.sh" $BASE $OLD "$REPO/tests/legacy_cases.tsv" "$REPO/tests/sample_cases.tsv" > $SIM/run/http_live.txt 2>&1
chk "第二段：完整整合測試（legacy_cases＋sample_cases）全過" grep -q '失敗 0$' $SIM/run/http_live.txt; tail -1 $SIM/run/http_live.txt
grep '^FAIL' $SIM/run/http_live.txt | head -5
bash "$REPO/tests/prod_acceptance.sh" live $BASE --host taiwanbible.com > $SIM/run/acc_live.txt 2>&1
chk "上線驗收清單（第二段）全過" grep -q '失敗 0$' $SIM/run/acc_live.txt; tail -1 $SIM/run/acc_live.txt; grep '^FAIL' $SIM/run/acc_live.txt
# ── 4b. r2：舊路徑會蓋過既有 regex location（正式站止血寫法）→ nginx-live 要停、什麼都不動 ──────
CONFL='    location ~* "^/web/bible/dailyverse\\.jsp(;|$)" { return 503; }   # tbv4sim-conflict-test'
S1=$(snap); SITE_BEFORE=$(sha256sum < $SITE)
awk -v l="$CONFL" '{print} /^[[:space:]]*server_name taiwanbible\.com;/ {print l}' $SITE > $SIM/run/site.c && cat $SIM/run/site.c > $SITE
step $DEPLOY nginx-live; rc=$?
chk "衝突注入：nginx-live 以非 0 結束" [ $rc != 0 ]
chk "衝突注入：訊息指出被蓋過的 regex location" grep -q '/web/bible/dailyverse.jsp 目前由這條 regex location 處理' $L
grep -vF 'tbv4sim-conflict-test' $SITE > $SIM/run/site.c && cat $SIM/run/site.c > $SITE
chk "衝突注入：site 檔拿掉測試行後與注入前逐位元組相同" [ "$SITE_BEFORE" = "$(sha256sum < $SITE)" ]
chk "衝突注入：受管檔案沒被動（指紋相同）" [ "$S1" = "$(snap)" ]
chk "衝突注入後線上仍是第二段（readChapter 301）" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 301 ]
# ── 4c. r3：PHP 停掉時舊網址退回舊站（不是 502），新目錄照樣 502（告警看得到）──────
$SIM/fpmctl.sh stop
chk "PHP 停掉：readChapter 200（退回舊站）" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 200 ]
chk "PHP 停掉：HEAD readChapter 200" [ "$(code_of -I "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 200 ]
chk "PHP 停掉：/chapter/JHN/3 502" [ "$(code_of "$BASE/chapter/JHN/3")" = 502 ]
$SIM/fpmctl.sh reload; sleep 1
chk "PHP 恢復：readChapter 301" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 301 ]
# ── 5. nginx -t 失敗自動還原（真的讓 nginx -t 失敗：proxy_pass 多一個參數）──────
cp $SIM/env.sh $SIM/env_bad.sh; echo 'OLD_UPSTREAM="http://127.0.0.1:8080 bogus"' >> $SIM/env_bad.sh
S1=$(snap)
$DEPLOY nginx-pre --env-file $SIM/env_bad.sh > $L 2>&1; rc=$?; sed 's/^/   /' $L
chk "故障注入：nginx-pre 以非 0 結束" [ $rc != 0 ]
chk "故障注入：訊息有『已自動還原』" grep -q '已自動還原' $L
chk "故障注入：受管檔案全部回到改前（指紋相同）" [ "$S1" = "$(snap)" ]
chk "故障注入：nginx -t 現在通過" nginx -t -q
chk "故障注入後線上仍是第二段（readChapter 301）" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 301 ]
# ── 6. 換版與換回 ──────────────────────────────────────────────
step $DEPLOY code --tar "$TARB" --commit "$SHAB"; chk "code B 成功" [ $? = 0 ]
chk "current 指向 B" [ "$(readlink $SIM/www/current)" = "releases/${SHAB:0:12}" ]
chk "換到 B 後 /chapter/JHN/3 200" [ "$(code_of "$BASE/chapter/JHN/3")" = 200 ]
step $ROLLBACK --release previous; chk "rollback --release previous 成功" [ $? = 0 ]
chk "current 回到 A" [ "$(readlink $SIM/www/current)" = "releases/${SHAA:0:12}" ]
step $DEPLOY switch-release "${SHAB:0:12}"; chk "再切回 B" [ "$(readlink $SIM/www/current)" = "releases/${SHAB:0:12}" ]
chk "release 內容被改會被擋" bash -c "echo x >> $SIM/www/releases/${SHAA:0:12}/README.md; ! $DEPLOY code --tar $TARA --commit $SHAA $E >/dev/null 2>&1"
# ── 7. 回滾 ────────────────────────────────────────────────────
step $ROLLBACK --to pre; chk "rollback --to pre 成功" [ $? = 0 ]; sleep 1
S1=$(snap); step $ROLLBACK --to pre; chk "rollback --to pre 第二次：無變更" ran_quiet $L; chk "指紋不變" [ "$S1" = "$(snap)" ]
chk "回到第一段：舊網址不轉" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 200 ]
chk "回到第一段：新目錄照常" [ "$(code_of "$BASE/verse/JHN/3/16")" = 200 ]
step $ROLLBACK --to none; chk "rollback --to none 成功" [ $? = 0 ]; sleep 1
step $ROLLBACK --to none; chk "rollback --to none 第二次也成功" [ $? = 0 ]
chk "site 檔與部署前逐位元組相同" [ "$ORIG_SHA" = "$(sha256sum < $SITE)" ]
chk "snippets 全刪" [ -z "$(ls $SIM/snippets)" ]
chk "pool 已刪、socket 消失" bash -c "[ ! -e $SIM/fpm/pool.d/tbv4sim.conf ] && sleep 2 && [ ! -S $SIM/run/tbv4sim.sock ]"
chk "nginx -T 沒有 tbv4sim_" bash -c "! nginx -T 2>/dev/null | grep -q tbv4sim_"
chk "/chapter/JHN/3 回到舊站行為" [ "$(code_of "$BASE/chapter/JHN/3")" != 200 ]
bash "$REPO/tests/prod_acceptance.sh" none $BASE --host taiwanbible.com > $SIM/run/acc_none.txt 2>&1
chk "上線驗收清單（回滾後）全過" grep -q '失敗 0$' $SIM/run/acc_none.txt; tail -1 $SIM/run/acc_none.txt; grep '^FAIL' $SIM/run/acc_none.txt
chk "舊站經 $SIM_PORT 仍可達" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 200 ]
# ── 8. 回滾後再部署（證明可從乾淨狀態重來）＋最後拆除 ────────────────
for a in fpm nginx-pre nginx-live; do step $DEPLOY $a; done
chk "回滾後重新部署第二段：readChapter 301" [ "$(code_of "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 301 ]
mkdir -p /opt/tbv4sim-logs; cp $SIM/run/acc_*.txt $SIM/run/http_*.txt /opt/tbv4sim-logs/ 2>/dev/null
ls -1 $SIM/backups | grep -v '^\.' | head -40 > /opt/tbv4sim-backups-list.txt
echo; echo "部署腳本模擬：通過 $pass、失敗 $fail"
teardown
echo "現有測試站不受影響：8093 /chapter/JHN/3 → $(code_of http://127.0.0.1:8093/chapter/JHN/3)；MariaDB 連線數 $(mariadb -N -e "SHOW GLOBAL STATUS LIKE 'Threads_connected'" | cut -f2)"
[ $fail = 0 ]
