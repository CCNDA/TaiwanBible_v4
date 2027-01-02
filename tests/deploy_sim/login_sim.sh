#!/usr/bin/env bash
# v4 登入上線＋還原 全流程模擬（bruno-lab，模擬 vm05 一個 server：127.0.0.1:8095）。小布 工作線 2027-01-02。
#   sudo bash login_sim.sh <merged 解開目錄> <A 波解開目錄> <merged tar> <merged sha12> <A 波 tar> <A 波 sha12>
# 照 docs/v4_login_deploy.md 的順序：A 波 nginx-pre 已上 → S1 fpm → S2 preflight → S3 keys → S4 dirs → S5 oldsite → S6 nginx → S7 code＋nginx-pre
# → 驗收＋e2e → A 波 nginx-live → 還原（switch-release → off-nginx → off-oldsite）→ 金鑰演練 → 拆除。
# 金鑰、nonce、session 用測試站現有實際路徑（Tomcat 與 auth.php 讀的是它們）；金鑰內容一律不印。
set -uo pipefail
M=$1 A=$2 TARM=$3 SHAM=$4 TARA=$5 SHAA=$6
SIMD=/opt/tbv4loginsim
SITE=/etc/nginx/sites-enabled/tbv4loginsim
BASE=http://127.0.0.1:8095
HERE=$(cd "$(dirname "$0")" && pwd)
EW="--env-file $SIMD/env_wave.sh"; EL="--env-file $SIMD/env_login.sh"; EK="--env-file $SIMD/env_keys.sh"
WM="bash $M/deploy/vm05_deploy_wave_a.sh"; WA="bash $A/deploy/vm05_deploy_wave_a.sh"
LM="bash $M/deploy/vm05_deploy_login.sh"
JSPSRC=$M/deploy/oldsite/web/v4sso.jsp
pass=0; fail=0
ok() { pass=$((pass+1)); echo "PASS $*"; }
ng() { fail=$((fail+1)); echo "FAIL $*"; }
chk() { local n=$1; shift; if "$@"; then ok "$n"; else ng "$n"; fi; }
code() { curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$@"; }
loc() { curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 20 "$@"; }
run() { echo "--- $*"; "$@" > "$SIMD/last.out" 2>&1; local rc=$?; sed 's/^/    /' "$SIMD/last.out"; echo "    rc=$rc"; return $rc; }
quiet() { grep -q "沒有變更\|已是目標\|已放好且內容未變\|不動\|已指向" "$SIMD/last.out"; }
sha() { sha256sum "$1" | cut -c1-16; }
hdr() { echo; echo "### $(date '+%F %T %z') $*"; }

hdr "準備：模擬 site（8095）＋模擬目錄"
[ -e "$SIMD" ] && { echo "$SIMD 已存在，先拆掉上一輪"; exit 1; }
mkdir -p "$SIMD/ROOT/web" && chown -R tomcat:tomcat "$SIMD/ROOT"
cp "$HERE/env_wave.sh" "$HERE/env_login.sh" "$HERE/env_keys.sh" "$SIMD/"
cp "$HERE/tbv4loginsim.site" "$SITE"
SITEPRE=$(sha "$SITE")
FPMLOG0=$(wc -l < /var/log/php8.5-fpm.log)   # 只看本輪新增的 php-fpm log（早上 L5 反證故意產生過 open_basedir 警告）
nginx -t 2>/dev/null && systemctl reload nginx; sleep 1
chk "模擬 site 起來（/ 轉測試站舊站）" [ "$(code $BASE/web/v4sso.jsp)" != 000 ]

hdr "W：A 波 r3（$SHAA）code＋fpm＋nginx-pre（＝上線前狀態）"
run $WA code --tar "$TARA" --commit "$SHAA" $EW; chk "W code" [ $? = 0 ]
run $WA fpm $EW; chk "W fpm" [ $? = 0 ]
run $WA nginx-pre $EW; chk "W nginx-pre" [ $? = 0 ]
chk "W /chapter/JHN/3 200" [ "$(code $BASE/chapter/JHN/3)" = 200 ]
chk "W /auth/login 404" [ "$(code $BASE/auth/login)" = 404 ]
SITE0=$(sha "$SITE"); echo "改前 site sha16 $SITE0"
run $LM preflight $EL; chk "L0 preflight 擋下（A 波 pool 沒有登入設定）" [ $? != 0 ]

hdr "S1 fpm（$SHAM 的 pool）"
run $WM fpm $EW; chk "S1 fpm" [ $? = 0 ]
chk "S1 pool open_basedir 含登入路徑" grep -qE 'open_basedir\] = .*/etc/taiwanbible-v4/.*/var/lib/tbv4/' /etc/php/8.5/fpm/pool.d/tbv4loginsim.conf
chk "S1 /chapter/JHN/3 仍 200" [ "$(code $BASE/chapter/JHN/3)" = 200 ]
hdr "S2 preflight"
run $LM preflight $EL; chk "S2 preflight 全過" [ $? = 0 ]
hdr "S3 keys（測試站已有一對 → 不動）"
run $LM keys $EL; chk "S3 keys rc=0" [ $? = 0 ]; chk "S3 keys 沒有重產" quiet
hdr "S4 dirs"
run $LM dirs $EL; chk "S4 dirs" [ $? = 0 ]
run $LM dirs $EL; chk "S4 dirs 第二次沒有變更" quiet
hdr "S5 oldsite"
run $LM oldsite --src "$JSPSRC" --sha256 "$(sha256sum "$JSPSRC" | cut -d' ' -f1)" $EL; chk "S5 oldsite" [ $? = 0 ]
run $LM oldsite --src "$JSPSRC" $EL; chk "S5 oldsite 第二次沒有變更" quiet
chk "S5 v4sso.jsp 內容相同" cmp -s "$SIMD/ROOT/web/v4sso.jsp" "$JSPSRC"

hdr "S6 反證：site 檔注入會命中 /auth 的 regex → nginx 步驟要停、什麼都不寫"
cp -a "$SITE" "$SIMD/site.bak"
awk '{print} /server_name tbv4loginsim.local;/{print "    location ~* ^/(auth|member)/ { return 403; }  # 注入測試"}' "$SIMD/site.bak" > "$SITE"
run $LM nginx $EL; rc=$?
chk "S6 注入：nginx 步驟停下（rc≠0）" [ $rc != 0 ]
chk "S6 注入：印出衝突那一行" grep -q "注入測試" "$SIMD/last.out"
chk "S6 注入：沒有寫 auth snippet" [ ! -e /etc/nginx/snippets/tbv4loginsim_auth.conf ]
cat "$SIMD/site.bak" > "$SITE"; rm -f "$SIMD/site.bak"
chk "S6 注入還原：site 與改前相同" [ "$(sha "$SITE")" = "$SITE0" ]

hdr "S6 nginx"
run $LM nginx $EL; chk "S6 nginx" [ $? = 0 ]
chk "S6 印衝突檢查 0 筆命中" grep -q "0 筆命中" "$SIMD/last.out"
run $LM nginx $EL; chk "S6 nginx 第二次沒有變更" quiet
chk "S6 /auth/login 404（current 還是 A 波）" [ "$(code $BASE/auth/login)" = 404 ]
chk "S6 /chapter/JHN/3 200" [ "$(code $BASE/chapter/JHN/3)" = 200 ]
hdr "R1 壞範本 → nginx -t 失敗要自動還原"
rm -rf "$SIMD/badrepo"; cp -a "$M/deploy" "$SIMD/badrepo"
echo "this_is_not_a_directive on;" >> "$SIMD/badrepo/nginx/prod/tbv4_auth.conf.DRAFT"
A0=$(sha /etc/nginx/snippets/tbv4loginsim_auth.conf)
run bash "$SIMD/badrepo/vm05_deploy_login.sh" nginx $EL; chk "R1 壞範本 rc≠0" [ $? != 0 ]
chk "R1 auth snippet 還原" [ "$(sha /etc/nginx/snippets/tbv4loginsim_auth.conf)" = "$A0" ]
chk "R1 nginx -t 仍通過" nginx -t -q
rm -rf "$SIMD/badrepo"

hdr "S7 code $SHAM＋nginx-pre"
run $WM code --tar "$TARM" --commit "$SHAM" $EW; chk "S7 code" [ $? = 0 ]
run $WM nginx-pre $EW; chk "S7 nginx-pre" [ $? = 0 ]
r=$(loc "$BASE/auth/login?next=/chapter/JHN/3"); echo "    /auth/login → $r"
chk "S7 /auth/login 302 到 v4sso.jsp?st=32hex&next=%2Fchapter%2FJHN%2F3" bash -c "[[ '$r' =~ ^302\ .*/web/v4sso\.jsp\?st=[0-9a-f]{32}\&next=%2Fchapter%2FJHN%2F3$ ]]"
run $LM preflight $EL; chk "S7 後 preflight 全過" [ $? = 0 ]
for s in "$WM fpm $EW" "$LM keys $EL" "$LM dirs $EL" "$LM oldsite --src $JSPSRC $EL" "$LM nginx $EL" "$WM nginx-pre $EW"; do
  run $s; chk "重跑沒有變更：${s##*deploy/}" quiet
done

hdr "驗收（匿名）"
chk "A /chapter/JHN/3 200" [ "$(code $BASE/chapter/JHN/3)" = 200 ]
chk "A /daily/ 200" [ "$(code $BASE/daily/)" = 200 ]
chk "A GET /auth/callback 405" [ "$(code $BASE/auth/callback)" = 405 ]
chk "A GET /auth/logout 405" [ "$(code $BASE/auth/logout)" = 405 ]
chk "A /auth/other 404" [ "$(code $BASE/auth/other)" = 404 ]
chk "A POST /auth/callback tbt=x 400" [ "$(code -X POST -d tbt=x $BASE/auth/callback)" = 400 ]
chk "A POST /auth/logout 沒 CSRF 403" [ "$(code -X POST $BASE/auth/logout)" = 403 ]
h=$(curl -s -D - -o /dev/null --max-time 20 "$BASE/auth/login" | tr -d '\r')
chk "A tbv4_st cookie Max-Age=600 path=/auth/ HttpOnly SameSite=Lax" bash -c "grep -i '^set-cookie: tbv4_st=' <<<'$h' | grep -qi 'max-age=600' && grep -i '^set-cookie: tbv4_st=' <<<'$h' | grep -qi 'path=/auth/' && grep -i '^set-cookie: tbv4_st=' <<<'$h' | grep -qi httponly && grep -i '^set-cookie: tbv4_st=' <<<'$h' | grep -qi 'samesite=lax'"
chk "A Cache-Control no-store" bash -c "grep -qi '^cache-control:.*no-store' <<<'$h'"
for n in "https://evil.example/" "//evil.example/"; do
  r=$(loc "$BASE/auth/login?next=$n"); chk "A next=$n 改回 /chapter/" bash -c "[[ '$r' == *next=%2Fchapter%2F ]]"
done
chk "A GET /web/v4sso.jsp 302 /chapter/" bash -c "[[ '$(loc $BASE/web/v4sso.jsp)' == 302* ]]"

hdr "登入端對端（tests/auth_e2e.py 改打 8095）"
sed "s#^BASE = 'http://127.0.0.1:8093'#BASE = '$BASE'#" "$M/tests/auth_e2e.py" > "$SIMD/auth_e2e_8095.py"
chk "e2e 腳本已改 BASE" grep -q "^BASE = '$BASE'" "$SIMD/auth_e2e_8095.py"
S0=$(find /var/lib/tbv4/sessions -type f | wc -l)
cat /etc/taiwanbible-lab/test_account_v4sso | python3 "$SIMD/auth_e2e_8095.py" > "$SIMD/e2e.out" 2>&1; rc=$?
grep -E '^(FAIL|auth e2e)' "$SIMD/e2e.out"; grep -c '^PASS' "$SIMD/e2e.out" | sed 's/^/    PASS 行數 /'
chk "e2e 全過（rc=0、fail 0）" bash -c "[ $rc = 0 ] && grep -q 'fail 0' '$SIMD/e2e.out'"
chk "session 檔落在 /var/lib/tbv4/sessions" [ "$(find /var/lib/tbv4/sessions -type f | wc -l)" -gt "$S0" ]
chk "php-fpm log 本輪沒有 open_basedir 警告" bash -c "! tail -n +$((FPMLOG0+1)) /var/log/php8.5-fpm.log | grep -q 'open_basedir restriction'"

hdr "A 波 nginx-live（登入已上之後）"
run $WM nginx-live $EW; chk "nginx-live" [ $? = 0 ]
chk "live 後 /auth/login 仍 302" [ "$(code $BASE/auth/login)" = 302 ]
chk "live 後 readChapter 舊網址 301" [ "$(code "$BASE/web/bible/readChapter.jsp?Book=43&Chapter=3")" = 301 ]
chk "live 後舊路徑清單不含 bibleVerseTool（hold；不實打：lab 舊站這頁每次漏一條 DB 連線）" bash -c "! grep -q bibleVerseTool /etc/nginx/snippets/tbv4loginsim_legacy_locations.conf && grep -q readChapter /etc/nginx/snippets/tbv4loginsim_legacy_locations.conf"
run $LM preflight $EL; chk "live 後 login preflight 仍全過" [ $? = 0 ]
run $WM nginx-pre $EW; chk "退回第一段 nginx-pre" [ $? = 0 ]

hdr "還原：R0 判版本 → 第 1 層 switch-release＋off-nginx → 第 2 層 off-oldsite"
run $LM status $EL
run $WM switch-release "$SHAA" $EW; chk "R switch-release A 波" [ $? = 0 ]
chk "R switch 後 /auth/login 404" [ "$(code $BASE/auth/login)" = 404 ]
run $WA nginx-pre $EW; chk "R A 波版 nginx-pre" [ $? = 0 ]
run $LM off-nginx $EL; chk "R off-nginx" [ $? = 0 ]
chk "R off-nginx 後 site 與上線前逐位元組相同" [ "$(sha "$SITE")" = "$SITE0" ]
run $LM off-nginx $EL; chk "R off-nginx 第二次沒有變更" quiet
chk "R /auth/login 404、/chapter/ 200" bash -c "[ \$(curl -s -o /dev/null -w '%{http_code}' $BASE/auth/login) = 404 ] && [ \$(curl -s -o /dev/null -w '%{http_code}' $BASE/chapter/JHN/3) = 200 ]"
run $LM off-oldsite $EL; chk "R off-oldsite" [ $? = 0 ]
chk "R v4sso.jsp 已移走" [ ! -e "$SIMD/ROOT/web/v4sso.jsp" ]
run $LM off-oldsite $EL; chk "R off-oldsite 第二次沒有變更" quiet

hdr "第 3 層：金鑰（模擬路徑，不動測試站實際金鑰）"
mkdir -p "$SIMD/etc_old" "$SIMD/etc_v4" "$SIMD/var_tbv4"
run $LM keys $EK; chk "K 產生" [ $? = 0 ]
run $LM status $EK
chk "K 兩份相同且格式對" bash -c "cmp -s $SIMD/etc_v4/tbv4_tbt.key $SIMD/etc_old/tbv4_tbt.key && grep -qxE '[0-9a-f]{64}' $SIMD/etc_v4/tbv4_tbt.key"
run $LM keys $EK; chk "K 第二次不動" quiet
cp -a "$SIMD/etc_old/tbv4_tbt.key" "$SIMD/k.hold"; rm -f "$SIMD/etc_old/tbv4_tbt.key"
run $LM keys $EK; chk "K 只剩一份時拒絕" [ $? != 0 ]
mv "$SIMD/k.hold" "$SIMD/etc_old/tbv4_tbt.key"
run $LM off-keys $EK; chk "K off-keys" [ $? = 0 ]
chk "K off-keys 後兩份都不在" bash -c "[ ! -e $SIMD/etc_v4/tbv4_tbt.key ] && [ ! -e $SIMD/etc_old/tbv4_tbt.key ]"

hdr "拆除"
run $WA uninstall --purge-code $EW; chk "uninstall" [ $? = 0 ]
chk "uninstall 後 site 與 A 波上線前相同" [ "$(sha "$SITE")" = "$SITEPRE" ]
rm -f "$SITE" /etc/nginx/snippets/tbv4loginsim_*; nginx -t -q && systemctl reload nginx
rm -rf /var/lib/tbv4/sessions "$SIMD"
sleep 2
chk "8095 不再監聽" [ "$(code $BASE/)" = 000 ]
chk "pool.d 只剩 www.conf" [ "$(ls /etc/php/8.5/fpm/pool.d/)" = www.conf ]
chk "測試站 8093 /chapter/JHN/3 200" [ "$(code http://127.0.0.1:8093/chapter/JHN/3)" = 200 ]
chk "測試站 8093 /auth/login 302" [ "$(code http://127.0.0.1:8093/auth/login)" = 302 ]
echo; echo "登入上線模擬：通過 $pass、失敗 $fail"
[ $fail = 0 ]
