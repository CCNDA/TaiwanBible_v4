#!/usr/bin/env bash
# v4 會員登入（乙）正式站部署腳本。小布 2027-01-02，票 1221671980614421（母票 1221672383170955）。
# 做的事：v4 專用 HMAC 金鑰（兩份同內容）、nonce／session 目錄、舊站 web/v4sso.jsp、nginx 三條 /auth/ 網址。
# 前置（preflight 會查）：A 波已用 vm05_deploy_wave_a.sh 上了 code＋fpm＋nginx-pre，而且 fpm 是【本分支】的版本
#   （pool 的 open_basedir 要含 $TB_AUTH_ETC 與 $TB_AUTH_VAR、session.save_path 指到 $TB_AUTH_VAR/sessions）。
# 可重複執行：每步先比對現況，相同就不動、不 reload。改檔前備份到 $BACKUP_ROOT/<時間>-<動作>-<pid>/，nginx -t 失敗自動還原。
#
# 用法（root；vm05 上 sudo bash …）：
#   preflight                   唯讀檢查，不改任何東西；有 ❌ 就不要往下做
#   keys                        產生金鑰寫兩份：$KEY_OLD（root:$KEY_OLD_GROUP 640）、$KEY_V4（root:$FPM_USER 640）；已有且相同就不動
#   dirs                        $TB_AUTH_VAR、tbt_nonce、sessions（$FPM_USER 700）
#   oldsite --src <v4sso.jsp> [--sha256 <值>]   放舊站 $JSP（$JSP_OWNER $JSP_MODE）；相同就不動
#   nginx                       snippets/${P}_auth.conf＋${P}_auth_locations.conf，site 檔在 A 波 include 那行之後插一行 include
#   off-nginx                   拿掉 include 行與兩個 snippet（/auth/* 回到舊站，與上線前相同）
#   off-oldsite                 移走 $JSP（留在備份目錄，不刪）
#   off-keys                    移走兩份金鑰（留在備份目錄）→ v4 回「會員登入暫時停用」、舊站不簽
#   off-sessions                刪掉 $TB_AUTH_VAR/sessions 裡全部 v4 session 檔（已登入的人全部變訪客）＋超過 300 秒的 nonce 檔
#   rollback-check --rel <sha12>  唯讀：確認 releases/<sha12> 是可回退的 A 波版（不含 auth.php、r2 以後），不符就停
#   status                      印目前狀態（金鑰只印有無、權限、格式、是否相同，不印內容）
# 共通選項：--env-file <檔>（覆寫下面的預設值，bruno-lab 模擬用）、--dry-run
# 結束碼：0 成功／1 一般錯誤（沒改或已自動還原）／3 reload 失敗、已回復改前檔案且實際路由與改前相同（停，不要做下一步）
#         4 無法確認已回復 → 人工接手（不要重跑其他步驟、不要做 S7）
set -euo pipefail
umask 022

# ── 預設值＝vm05 正式主機 ───────────────────────────────────────────
TB_ROOT=/var/www/tb-v4
FPM_POOL_FILE=/etc/php/8.3/fpm/pool.d/tbv4.conf
FPM_SOCK=/run/php/php8.3-fpm-tbv4.sock
FPM_USER=www-data
TB_AUTH_ETC=/etc/taiwanbible-v4
TB_AUTH_VAR=/var/lib/tbv4
KEY_V4=/etc/taiwanbible-v4/tbv4_tbt.key
KEY_OLD=/etc/taiwanbible/tbv4_tbt.key
KEY_OLD_GROUP=tomcat
LOVEUNO_KEY=/etc/taiwanbible/loveuno_tbt.key     # 對照：v4 的金鑰不可與愛諾園那把相同
JSP=/home2/ubuntu/taiwanbible/ROOT/web/v4sso.jsp
JSP_OWNER=ubuntu:ubuntu
JSP_MODE=664
NGINX_SITE=/etc/nginx/sites-enabled/taiwanbible.com
WAVE_MARK="# tbv4-wave-a managed by vm05_deploy_wave_a.sh"   # A 波 include 那一行的註記（插在它後面）
SNIPPET_DIR=/etc/nginx/snippets
SNIP_PREFIX=tbv4
TB_ENV_VALUE=prod
NGINX_TEST_CMD="nginx -t"
NGINX_RELOAD_CMD="systemctl reload nginx"
NGINX_DUMP_CMD="nginx -T"
# 實際路由回讀：在本機打自己的 nginx（不經 Cloudflare）。路徑只用 GET 無副作用的（/auth/login 上線前是舊站 404、/ 是舊站首頁）
PROBE_BASE=https://taiwanbible.com
PROBE_CURL="curl -sk --max-time 15 --resolve taiwanbible.com:443:127.0.0.1"
PROBE_PATHS="/auth/login /auth/other /chapter/JHN/3 /"
BACKUP_ROOT=/root/bruno_backups/tbv4_login
TICKET=1221671980614421

ACTION=${1:-}; [ $# -gt 0 ] && shift
SRC=""; SRC_SHA=""; DRY=0; ENV_FILE=""; REL=""
while [ $# -gt 0 ]; do
  case $1 in
    --src) SRC=$2; shift 2 ;;
    --sha256) SRC_SHA=$2; shift 2 ;;
    --env-file) ENV_FILE=$2; shift 2 ;;
    --rel) REL=$2; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    *) echo "不認得的參數：$1" >&2; exit 2 ;;
  esac
done
if [ -n "$ENV_FILE" ]; then
  # shellcheck disable=SC1090
  . "$ENV_FILE"
fi

P=$SNIP_PREFIX
CUR=$TB_ROOT/current
NONCE_DIR=$TB_AUTH_VAR/tbt_nonce
SESS_DIR=$TB_AUTH_VAR/sessions
F_AUTH=$SNIPPET_DIR/${P}_auth.conf
F_AUTHLOC=$SNIPPET_DIR/${P}_auth_locations.conf
MARK="# ${P}-auth managed by vm05_deploy_login.sh（票 $TICKET）"
INCLUDE_LINE="    include $F_AUTHLOC;  $MARK"
TEMPLATE=$(cd "$(dirname "$0")" && pwd)/nginx/prod/tbv4_auth.conf.DRAFT
PENDING_NAME=.nginx_pending   # 改了 nginx 檔、reload 還沒確認完成時存在（內容＝那一步的備份目錄）

die() { echo "❌ $*" >&2; exit 1; }
say() { echo "▸ $*"; }
[ "$(id -u)" = 0 ] || die "要用 root 執行（sudo bash $0 …）"
[ -n "$ACTION" ] || { sed -n '2,21p' "$0"; exit 2; }

mkdir -p "$BACKUP_ROOT"; chmod 700 "$BACKUP_ROOT"
exec 9>"$BACKUP_ROOT/.lock"
flock -n 9 || die "另一個部署正在跑（$BACKUP_ROOT/.lock）"
LOG=$BACKUP_ROOT/deploy.log
PENDING=$BACKUP_ROOT/$PENDING_NAME
logline() { printf '%s\t%s\t%s\n' "$(date '+%F %T%z')" "$ACTION" "$*" >> "$LOG"; }
TMPD=$(mktemp -d); trap 'rm -rf "$TMPD"' EXIT

# ── 備份／還原（以「一步」為單位；與 vm05_deploy_wave_a.sh 同寫法）──────────
BK=""
bk_begin() { BK=$BACKUP_ROOT/$(date +%Y%m%d-%H%M%S)-$1-$$; mkdir -p "$BK"; chmod 700 "$BK"; : > "$BK/MANIFEST"; }
bk() {
  local f=$1 n
  grep -qxF "$f" <(cut -f2 "$BK/MANIFEST") && return 0
  n=$(wc -l < "$BK/MANIFEST")
  if [ -e "$f" ] || [ -L "$f" ]; then cp -a "$f" "$BK/$n"; printf 'existed\t%s\n' "$f" >> "$BK/MANIFEST"
  else printf 'absent\t%s\n' "$f" >> "$BK/MANIFEST"; fi
}
bk_restore() {
  local n=0 st f
  while IFS=$'\t' read -r st f; do
    if [ "$st" = existed ]; then rm -f "$f"; cp -a "$BK/$n" "$f"; else rm -f "$f"; fi
    n=$((n+1))
  done < "$BK/MANIFEST"
  say "已依 $BK 還原 $n 個檔案"
}
bk_drop_if_empty() { [ -s "$BK/MANIFEST" ] || rm -rf "$BK"; }

# ── 金鑰：只檢查格式與是否相同，絕不印內容 ─────────────────────────────
key_ok() { [ -f "$1" ] && grep -qxE '[0-9a-f]{64}' "$1" && [ "$(wc -l < "$1")" -le 1 ] && [ "$(tr -d '\n' < "$1" | wc -c)" = 64 ]; }
key_desc() {
  local f=$1
  if [ ! -e "$f" ]; then echo "無"; return; fi
  printf '%s %s、格式%s' "$(stat -c '%U:%G' "$f")" "$(stat -c '%a' "$f")" "$(key_ok "$f" && echo 對 || echo 不對)"
}
keys_state() { # → none／pair／partial／bad
  local a=0 b=0
  [ -e "$KEY_OLD" ] && a=1; [ -e "$KEY_V4" ] && b=1
  if [ $a = 0 ] && [ $b = 0 ]; then echo none; return; fi
  if [ $a = 1 ] && [ $b = 1 ] && key_ok "$KEY_OLD" && key_ok "$KEY_V4" && cmp -s "$KEY_OLD" "$KEY_V4"; then echo pair; return; fi
  if [ $a != $b ]; then echo partial; return; fi
  echo bad
}
keys_check_perm() {
  [ "$(stat -c '%U:%G %a' "$KEY_OLD")" = "root:$KEY_OLD_GROUP 640" ] || die "$KEY_OLD 權限不是 root:$KEY_OLD_GROUP 640"
  [ "$(stat -c '%U:%G %a' "$KEY_V4")" = "root:$FPM_USER 640" ] || die "$KEY_V4 權限不是 root:$FPM_USER 640"
  [ "$(stat -c '%U:%G %a' "$(dirname "$KEY_V4")")" = "root:$FPM_USER 750" ] || die "$(dirname "$KEY_V4") 不是 root:$FPM_USER 750"
  if [ -f "$LOVEUNO_KEY" ] && cmp -s "$KEY_V4" "$LOVEUNO_KEY"; then die "v4 金鑰與愛諾園那把相同，不可以"; fi
}

do_keys() {
  case $(keys_state) in
    pair) keys_check_perm; say "兩份金鑰已在、格式對、內容相同、與愛諾園不同，沒有變更"; return 0 ;;
    partial) die "只有一份金鑰存在（$KEY_OLD：$(key_desc "$KEY_OLD")；$KEY_V4：$(key_desc "$KEY_V4")），停下來人工看，不要覆蓋" ;;
    bad) die "兩份金鑰都在但格式不對或內容不同，停下來人工看（要整組換就先 off-keys 再 keys）" ;;
  esac
  getent group "$KEY_OLD_GROUP" >/dev/null || die "沒有群組 $KEY_OLD_GROUP"
  id "$FPM_USER" >/dev/null 2>&1 || die "沒有使用者 $FPM_USER"
  [ -d "$(dirname "$KEY_OLD")" ] || die "$(dirname "$KEY_OLD") 不存在（舊站金鑰目錄應已存在，愛諾園那把在裡面）"
  if [ $DRY = 1 ]; then say "(dry-run) 會產生金鑰寫 $KEY_OLD 與 $KEY_V4、建 $(dirname "$KEY_V4")（root:$FPM_USER 750）"; return 0; fi
  bk_begin keys; bk "$KEY_OLD"; bk "$KEY_V4"
  install -d -o root -g "$FPM_USER" -m 750 "$(dirname "$KEY_V4")"
  ( umask 077; openssl rand -hex 32 | tr -d '\n' > "$TMPD/k" )
  key_ok "$TMPD/k" || { rm -f "$TMPD/k"; die "產生的金鑰格式不對"; }
  install -o root -g "$KEY_OLD_GROUP" -m 640 "$TMPD/k" "$KEY_OLD"
  install -o root -g "$FPM_USER" -m 640 "$TMPD/k" "$KEY_V4"
  rm -f "$TMPD/k"
  [ "$(keys_state)" = pair ] || { bk_restore; die "寫完回讀不是一對相同的金鑰，已還原"; }
  keys_check_perm
  say "金鑰已寫兩份（$KEY_OLD：$(key_desc "$KEY_OLD")；$KEY_V4：$(key_desc "$KEY_V4")）、內容相同、與愛諾園不同"
  logline "keys 新建（備份 $BK）"
}

do_off_keys() {
  [ -e "$KEY_OLD" ] || [ -e "$KEY_V4" ] || { say "兩份金鑰都不在，沒有變更"; return 0; }
  if [ $DRY = 1 ]; then say "(dry-run) 會移走 $KEY_OLD、$KEY_V4"; return 0; fi
  bk_begin off-keys; bk "$KEY_OLD"; bk "$KEY_V4"
  rm -f "$KEY_OLD" "$KEY_V4"
  say "兩份金鑰已移到 $BK（v4 改回「會員登入暫時停用」、舊站不簽）"
  logline "keys 移走（備份 $BK）"
}

# ── 目錄 ────────────────────────────────────────────────────────────
dir_ok() { [ -d "$1" ] && [ "$(stat -c '%U:%G %a' "$1")" = "$FPM_USER:$FPM_USER 700" ]; }
do_dirs() {
  local d changed=0
  for d in "$TB_AUTH_VAR" "$NONCE_DIR" "$SESS_DIR"; do
    dir_ok "$d" && continue
    if [ $DRY = 1 ]; then say "(dry-run) 會建／修 $d → $FPM_USER:$FPM_USER 700（現在：$( [ -e "$d" ] && stat -c '%U:%G %a' "$d" || echo 無)）"; continue; fi
    logline "dirs $d：$( [ -e "$d" ] && stat -c '%U:%G %a' "$d" || echo 無) → $FPM_USER:$FPM_USER 700"
    install -d -o "$FPM_USER" -g "$FPM_USER" -m 700 "$d"; changed=1
  done
  [ $DRY = 1 ] && return 0
  for d in "$TB_AUTH_VAR" "$NONCE_DIR" "$SESS_DIR"; do dir_ok "$d" || die "$d 不是 $FPM_USER:$FPM_USER 700"; done
  runuser -u "$FPM_USER" -- test -w "$NONCE_DIR" -a -w "$SESS_DIR" || die "$FPM_USER 寫不進 $NONCE_DIR 或 $SESS_DIR"
  [ $changed = 1 ] && say "目錄已就緒（$TB_AUTH_VAR、tbt_nonce、sessions：$FPM_USER 700）" || say "目錄已是目標狀態，沒有變更"
}

# ── 舊站 v4sso.jsp ───────────────────────────────────────────────────
do_oldsite() {
  [ -n "$SRC" ] && [ -f "$SRC" ] || die "要給 --src <v4sso.jsp>（repo 的 deploy/oldsite/web/v4sso.jsp）"
  grep -qF 'static final String V4T_KEY_FILE' "$SRC" && grep -qF 'action="/auth/callback"' "$SRC" || die "$SRC 看起來不是 v4sso.jsp"
  if [ -n "$SRC_SHA" ]; then [ "$(sha256sum "$SRC" | cut -d' ' -f1)" = "$SRC_SHA" ] || die "$SRC 的 sha256 不符"; fi
  [ -d "$(dirname "$JSP")" ] || die "$(dirname "$JSP") 不存在"
  if [ -f "$JSP" ] && cmp -s "$JSP" "$SRC" && [ "$(stat -c '%U:%G %a' "$JSP")" = "$JSP_OWNER $JSP_MODE" ]; then say "$JSP 已是目標版本，沒有變更"; return 0; fi
  if [ $DRY = 1 ]; then say "(dry-run) 會放 $JSP（$JSP_OWNER $JSP_MODE）"; return 0; fi
  bk_begin oldsite; bk "$JSP"
  install -o "${JSP_OWNER%%:*}" -g "${JSP_OWNER##*:}" -m "$JSP_MODE" "$SRC" "$JSP"
  touch "$JSP"   # 讓 Tomcat 以修改時間判定要重新編譯
  cmp -s "$JSP" "$SRC" || { bk_restore; die "回讀 $JSP 與來源不同，已還原"; }
  say "已放 $JSP（$(stat -c '%U:%G %a' "$JSP")，sha256 前 12 碼 $(sha256sum "$JSP" | cut -c1-12)）"
  logline "oldsite 放 $JSP（備份 $BK）"
}
do_off_oldsite() {
  [ -e "$JSP" ] || { say "$JSP 不在，沒有變更"; return 0; }
  if [ $DRY = 1 ]; then say "(dry-run) 會移走 $JSP"; return 0; fi
  bk_begin off-oldsite; bk "$JSP"; rm -f "$JSP"
  say "$JSP 已移到 $BK"
  logline "oldsite 移走 $JSP（備份 $BK）"
}

# ── nginx ───────────────────────────────────────────────────────────
# 實際路由指紋（狀態碼＋轉址目標；state 亂數正規化）與受管檔案指紋，reload 失敗時拿來比「改前」
probe() {
  local p
  for p in $PROBE_PATHS; do
    printf '%s %s\n' "$p" "$($PROBE_CURL -o /dev/null -w '%{http_code} %{redirect_url}' "$PROBE_BASE$p" 2>/dev/null || true)"
  done | sed -E 's#(st=)[0-9a-f]{32}#\1<st>#'
}
files_sha() { local f; for f in "$NGINX_SITE" "$F_AUTH" "$F_AUTHLOC"; do if [ -e "$f" ]; then echo "$f $(sha256sum < "$f" | cut -c1-16)"; else echo "$f absent"; fi; done; }
FORCED=0
pre_snapshot() { # 改任何檔之前呼叫：記改前檔案 SHA 與實際路由；上次 reload 沒確認完成就強制重做
  files_sha > "$TMPD/sha.before"; probe > "$TMPD/probe.before"
  if [ -e "$PENDING" ]; then
    FORCED=1
    echo "⚠️ 上一次 nginx 變更的 reload 沒有確認完成（$(cat "$PENDING")）：檔案與線上可能不一致，這次不論檔案是否相同都會重新 reload 並回讀" >&2
  fi
}
manual() {
  echo "🆘 人工接手：$1" >&2
  echo "   檔案 改前 → 現在：" >&2; diff <(cat "$TMPD/sha.before") <(files_sha) | sed 's/^/   /' >&2 || true
  echo "   路由 改前 → 現在：" >&2; diff "$TMPD/probe.before" <(probe) | sed 's/^/   /' >&2 && echo "   （路由相同）" >&2 || true
  echo "   待確認標記留在 $PENDING；不要重跑本腳本其他步驟、不要做 S7。備份 $BK（MANIFEST 逐檔列出）" >&2
  logline "人工接手：$1（備份 $BK）"
  exit 4
}
reload_failed() { # nginx -t 過但 reload 回非零：回復備份 → 重驗設定 → 讓線上回到改前 → 比對改前 SHA 與實際路由
  local rc=$1 rc2=0
  echo "❌ nginx -t 通過，但 reload 回 $rc：" >&2; sed 's/^/   /' "$TMPD/rl.err" >&2
  logline "reload FAIL rc=$rc（備份 $BK）"
  [ $FORCED = 1 ] && manual "上一次沒確認完成的變更重新 reload 仍失敗（本次沒有可回復的改前檔案）"
  bk_restore
  files_sha > "$TMPD/sha.after"
  cmp -s "$TMPD/sha.before" "$TMPD/sha.after" || manual "回復後檔案 SHA 與改前不同"
  $NGINX_TEST_CMD 2>/dev/null || manual "回復後 nginx -t 失敗"
  $NGINX_RELOAD_CMD 2>/dev/null || rc2=$?   # 若剛才那次 reload 其實已生效，這次讓線上回到改前設定
  sleep 3
  probe > "$TMPD/probe.after"
  echo "   改前／回復後檔案 SHA：相同" >&2; sed 's/^/     /' "$TMPD/sha.after" >&2
  echo "   回復後實際路由（第二次 reload rc=$rc2）：" >&2; sed 's/^/     /' "$TMPD/probe.after" >&2
  cmp -s "$TMPD/probe.before" "$TMPD/probe.after" || manual "回復後實際路由與改前不同"
  rm -f "$PENDING"
  logline "reload FAIL → 已回復，SHA 與路由同改前（備份 $BK）"
  echo "⛔ reload 失敗（rc=$rc），已回復改前檔案（SHA 相同）、實際路由與改前相同。停在這一步：不要做下一步（S7），先查 reload 為什麼失敗（systemctl status nginx、error.log）" >&2
  exit 3
}
nginx_apply() {
  if [ $DRY = 1 ]; then say "(dry-run) 不跑 nginx -t／reload"; return 0; fi
  if ! $NGINX_TEST_CMD 2>"$TMPD/nt.err"; then
    sed 's/^/   /' "$TMPD/nt.err" >&2
    bk_restore
    if $NGINX_TEST_CMD 2>/dev/null; then say "還原後 nginx -t 通過（沒有 reload，線上設定未變）"
    else echo "⚠️ 還原後 nginx -t 仍失敗——問題不在本腳本改的檔，請人工檢查" >&2; fi
    logline "nginx -t FAIL → 已還原（備份 $BK）"
    die "nginx -t 失敗，已自動還原"
  fi
  printf '%s\t%s\n' "$BK" "$ACTION" > "$PENDING"
  local rc=0
  $NGINX_RELOAD_CMD 2>"$TMPD/rl.err" || rc=$?
  [ $rc = 0 ] || reload_failed $rc
  sleep 3   # reload 非同步：舊 worker 處理完手上的連線才換
  rm -f "$PENDING"
  say "nginx -t 通過，已 reload"; logline "nginx reload ok（備份 $BK）"
  say "實際路由（改後）："; probe | sed 's/^/   /'
}
write_if_diff() { # 0＝有改、1＝相同
  local dst=$1 src=$2
  if [ -f "$dst" ] && cmp -s "$dst" "$src"; then return 1; fi
  [ $DRY = 1 ] && { say "(dry-run) 會改 $dst"; return 0; }
  bk "$dst"; install -m 644 -o root -g root "$src" "$dst"; return 0
}
remove_if_present() { local f=$1; [ -e "$f" ] || return 1; [ $DRY = 1 ] && { say "(dry-run) 會刪 $f"; return 0; }; bk "$f"; rm -f "$f"; return 0; }
site_has_include() { grep -qF "$MARK" "$NGINX_SITE"; }

build_nginx_files() {
  [ -f "$TEMPLATE" ] || die "找不到範本 $TEMPLATE"
  sed -e "s#/var/www/tb-v4/current#$CUR#g" \
      -e "s#unix:/run/php/php8\.3-fpm-tbv4\.sock#unix:$FPM_SOCK#g" \
      -e "s#fastcgi_param TB_ENV prod;#fastcgi_param TB_ENV $TB_ENV_VALUE;#g" \
      "$TEMPLATE" > "$TMPD/auth"
  grep -qF "fastcgi_pass unix:$FPM_SOCK;" "$TMPD/auth" || die "render 後 fastcgi_pass 不是 unix:$FPM_SOCK"
  grep -qF "SCRIPT_FILENAME $CUR/v4/auth.php;" "$TMPD/auth" || die "render 後 SCRIPT_FILENAME 不對"
  cat > "$TMPD/authloc" <<EOF
$MARK
# v4 會員登入只有這三個網址進 auth.php；其他 /auth/* 照舊給舊站（舊站沒有 /auth/ 目錄）
location ~ "^/auth/(login|callback|logout)\$" { include $F_AUTH; }
EOF
}

preflight_nginx() {
  [ -f "$NGINX_SITE" ] || die "找不到 $NGINX_SITE"
  [ -L "$NGINX_SITE" ] && die "$NGINX_SITE 是捷徑；vm05 生效的是實體檔"
  local cnt; cnt=$(grep -cF "$WAVE_MARK" "$NGINX_SITE" || true)
  [ "$cnt" = 1 ] || die "A 波 include 行（$WAVE_MARK）在 $NGINX_SITE 出現 $cnt 次，不是 1 次：A 波 nginx-pre 還沒上，或被改過"
  [ -S "$FPM_SOCK" ] || die "php-fpm socket $FPM_SOCK 不存在"
  # 同一個 server 裡不可已有別的 /auth/ location（site 檔本身＋它 include 的檔，本腳本自己的 snippet 除外）
  local files=("$NGINX_SITE") inc g
  while IFS= read -r inc; do
    [[ $inc == /* ]] || inc=/etc/nginx/$inc
    for g in $inc; do [ -f "$g" ] && [ "$g" != "$F_AUTHLOC" ] && [ "$g" != "$F_AUTH" ] && files+=("$g"); done
  done < <(sed -nE 's/^[[:space:]]*include[[:space:]]+([^;[:space:]]+);.*/\1/p' "$NGINX_SITE")
  if grep -hE '^[[:space:]]*location[^{]*/auth' "${files[@]}" 2>/dev/null | grep -q .; then die "site 檔或它 include 的檔已經有 /auth 的 location，停下來人工看"; fi
  auth_conflicts "${files[@]}"
}

# 同 A 波 r2 的 legacy_conflicts（2027-01-02）：字面不含 /auth 的 regex location（例：止血、下架、擋副檔名）
# 也可能命中 /auth/login 等三條路徑——排在前面的會讓登入走不到 auth.php，排在後面的會被登入蓋掉。
# 把三條路徑拿去比 site 檔＋它 include 的檔（再往下一層 include）裡每個 location，命中就停。
# 判準：regex（~ ~*）用 search、= 用全等、^~ 用前綴、一般前綴只在長度 > 1 時算（location / 不算衝突：regex 本來就優先於它）。
auth_conflicts() {
  command -v python3 >/dev/null || die "找不到 python3，無法檢查 /auth 路徑與既有 location 是否衝突"
  if ! python3 - "$F_AUTH" "$F_AUTHLOC" "$@" > "$TMPD/auth_conflict" 2>&1 <<'PY'
import glob, os, re, sys
mine = {os.path.realpath(sys.argv[1]), os.path.realpath(sys.argv[2])}
paths = ['/auth/login', '/auth/callback', '/auth/logout']
seen, files = set(), []
def add(f, depth):
    rf = os.path.realpath(f)
    if rf in seen or rf in mine or not os.path.isfile(rf):
        return
    seen.add(rf); files.append(f)
    if depth >= 2:
        return
    for l in open(f, encoding='utf-8', errors='replace'):
        m = re.match(r'''\s*include\s+["']?([^;"'\s]+)["']?\s*;''', l)
        if m:
            inc = m.group(1)
            if not inc.startswith('/'):
                inc = '/etc/nginx/' + inc
            for g in sorted(glob.glob(inc)):
                add(g, depth + 1)
for f in sys.argv[3:]:
    add(f, 0)
loc = re.compile(r'''\s*location\s+(=|\^~|~\*|~)?\s*(?:"([^"]+)"|'([^']+)'|([^\s{]+))''')
bad = 0
for f in files:
    for n, l in enumerate(open(f, encoding='utf-8', errors='replace'), 1):
        m = loc.match(l)
        if not m:
            continue
        mod = m.group(1) or ''
        pat = next(x for x in m.group(2, 3, 4) if x is not None)
        hit = []
        if mod in ('~', '~*'):
            try:
                rx = re.compile(re.sub(r'\(\?<(?![=!])', '(?P<', pat), re.I if mod == '~*' else 0)
            except re.error:
                print(f'{f}:{n}: 無法解析這條 regex（保守當成衝突）：{pat[:100]}'); bad += 1; continue
            hit = [p for p in paths if rx.search(p)]
        elif mod == '=':
            hit = [p for p in paths if p == pat]
        elif mod == '^~' or len(pat) > 1:
            hit = [p for p in paths if p.startswith(pat)]
        for p in hit:
            print(f'{f}:{n}: {p} 會被這條 location 命中：{l.strip()[:140]}'); bad += 1
print(f'檢查 {len(files)} 個檔')
sys.exit(1 if bad else 0)
PY
  then
    sed 's/^/   /' "$TMPD/auth_conflict" >&2
    die "登入的三條 /auth 路徑會跟上面這些既有 location 衝突（可能是止血、下架或擋副檔名的規則）；停下來人工看"
  fi
  say "/auth 路徑衝突檢查：$(tail -1 "$TMPD/auth_conflict")、0 筆命中"
}

do_nginx() {
  preflight_nginx
  [ -f "$CUR/v4/auth.php" ] || echo "ℹ️ $CUR/v4/auth.php 還不在（current 還是 A 波版本）：/auth/* 會先回 404，直到 code 換到含登入的版本"
  build_nginx_files
  bk_begin nginx
  pre_snapshot
  local c=$FORCED
  write_if_diff "$F_AUTH" "$TMPD/auth" && c=1
  write_if_diff "$F_AUTHLOC" "$TMPD/authloc" && c=1
  if ! site_has_include; then
    if [ $DRY = 1 ]; then say "(dry-run) 會在 A 波 include 行之後插 include $F_AUTHLOC"; c=1
    else
      bk "$NGINX_SITE"
      awk -v mark="$WAVE_MARK" -v line="$INCLUDE_LINE" '{print} index($0, mark) {print line}' "$NGINX_SITE" > "$TMPD/site.new"
      cat "$TMPD/site.new" > "$NGINX_SITE"   # cat > 保留實體檔的擁有者與權限
      c=1
    fi
  fi
  if [ $c = 0 ]; then say "nginx 登入段已是目標狀態，沒有變更、不 reload"; rm -rf "$BK"; return 0; fi
  nginx_apply
  [ $DRY = 1 ] && return 0
  $NGINX_DUMP_CMD 2>/dev/null | grep -qF "$MARK" || { echo "⚠️ nginx -T 看不到 $MARK" >&2; exit 1; }
  $NGINX_DUMP_CMD 2>/dev/null | grep -qF "SCRIPT_FILENAME $CUR/v4/auth.php;" || { echo "⚠️ nginx -T 看不到 auth.php 的 SCRIPT_FILENAME" >&2; exit 1; }
  say "nginx -T 確認生效（備份 $BK）"
}

do_off_nginx() {
  bk_begin off-nginx
  pre_snapshot
  local c=$FORCED
  if site_has_include; then
    if [ $DRY = 1 ]; then say "(dry-run) 會從 $NGINX_SITE 拿掉 include"; c=1
    else bk "$NGINX_SITE"; grep -vF "$MARK" "$NGINX_SITE" > "$TMPD/site.new" || true; cat "$TMPD/site.new" > "$NGINX_SITE"; c=1; fi
  fi
  remove_if_present "$F_AUTHLOC" && c=1
  remove_if_present "$F_AUTH" && c=1
  if [ $c = 0 ]; then say "nginx 沒有登入段，沒有變更"; rm -rf "$BK"; return 0; fi
  nginx_apply
  [ $DRY = 1 ] && return 0
  if $NGINX_DUMP_CMD 2>/dev/null | grep -qF "$MARK"; then echo "⚠️ nginx -T 仍看得到 $MARK" >&2; exit 1; fi
  say "登入段已拿掉，/auth/* 回到舊站（備份 $BK）"
}

# ── session／回退前檢查 ─────────────────────────────────────────────
do_off_sessions() { # 已登入的 v4 session 全部失效（下次開頁就是訪客）；nonce 只清超過 300 秒的（新的要留著擋重放）
  [ -d "$SESS_DIR" ] || { say "$SESS_DIR 不在，沒有變更"; return 0; }
  local n o
  n=$(find "$SESS_DIR" -maxdepth 1 -type f -name 'sess_*' | wc -l)
  o=$( [ -d "$NONCE_DIR" ] && find "$NONCE_DIR" -maxdepth 1 -type f -mmin +5 | wc -l || echo 0)
  if [ $DRY = 1 ]; then say "(dry-run) 會刪 $n 個 session 檔、$o 個舊 nonce 檔"; return 0; fi
  find "$SESS_DIR" -maxdepth 1 -type f -name 'sess_*' -delete
  [ -d "$NONCE_DIR" ] && find "$NONCE_DIR" -maxdepth 1 -type f -mmin +5 -delete
  say "已刪 $n 個 session 檔、$o 個超過 5 分鐘的 nonce 檔；現在 session 檔 $(find "$SESS_DIR" -maxdepth 1 -type f -name 'sess_*' | wc -l) 個"
  logline "off-sessions 刪 $n 個 session、$o 個舊 nonce"
}
do_rollback_check() { # 唯讀：回退目標必須是不含登入的 A 波版（r2 以後），否則「切回去」仍有登入鈕
  [ -n "$REL" ] || die "要給 --rel <sha12>（上線前 current 的版本）"
  local d=$TB_ROOT/releases/$REL bad=0
  chk() { if eval "$2"; then echo "✅ $1"; else echo "❌ $1"; bad=1; fi; }
  chk "releases/$REL 存在且有 v4/front.php" "[ -f '$d/v4/front.php' ]"
  chk "releases/$REL 不含 v4/auth.php（沒有登入）" "[ ! -e '$d/v4/auth.php' ]"
  chk "releases/$REL 的 .tbv4_commit 開頭是 $REL" "[ \"\$(head -c ${#REL} '$d/.tbv4_commit' 2>/dev/null)\" = '$REL' ]"
  chk "releases/$REL 是 A 波 r2 以後（部署腳本有 legacy_conflicts）" "grep -q legacy_conflicts '$d/deploy/vm05_deploy_wave_a.sh'"
  chk "releases/$REL 的 verse-tool 是 hold" "grep -qP '^verse-tool\\t[^\\t]*\\thold\\t' '$d/docs/redirects.tsv'"
  [ $bad = 0 ] || die "回退目標 $REL 不合格：先用 vm05_deploy_wave_a.sh code 放好 A 波 r3（不含 auth.php）再來，缺就停"
  say "回退目標 $REL 合格（A 波、無登入）"
}

# ── 檢查與狀態 ──────────────────────────────────────────────────────
do_status() {
  echo "current：$(readlink "$CUR" 2>/dev/null || echo 無)；含 auth.php：$([ -f "$CUR/v4/auth.php" ] && echo 是 || echo 否)"
  echo "pool：$([ -f "$FPM_POOL_FILE" ] && echo 有 || echo 無)；socket：$([ -S "$FPM_SOCK" ] && echo 有 || echo 無)；pool 含登入設定：$(grep -qF "session.save_path] = $SESS_DIR" "$FPM_POOL_FILE" 2>/dev/null && grep -qE "open_basedir\] = .*$TB_AUTH_ETC/.*$TB_AUTH_VAR/" "$FPM_POOL_FILE" && echo 是 || echo 否)"
  echo "金鑰：$(keys_state)（舊站 $(key_desc "$KEY_OLD")；v4 $(key_desc "$KEY_V4")；與愛諾園$( [ -f "$KEY_V4" ] && [ -f "$LOVEUNO_KEY" ] && cmp -s "$KEY_V4" "$LOVEUNO_KEY" && echo 相同❌ || echo 不同)）"
  local d; for d in "$TB_AUTH_VAR" "$NONCE_DIR" "$SESS_DIR"; do echo "目錄 $d：$( [ -e "$d" ] && stat -c '%U:%G %a' "$d" || echo 無)"; done
  echo "舊站 $JSP：$( [ -f "$JSP" ] && echo "$(stat -c '%U:%G %a' "$JSP") sha256 $(sha256sum "$JSP" | cut -c1-12)" || echo 無)"
  echo "session 檔：$( [ -d "$SESS_DIR" ] && find "$SESS_DIR" -maxdepth 1 -type f -name 'sess_*' | wc -l || echo 無) 個；nonce 檔：$( [ -d "$NONCE_DIR" ] && find "$NONCE_DIR" -maxdepth 1 -type f | wc -l || echo 無) 個；reload 待確認標記：$( [ -e "$PENDING" ] && echo "有（$(cat "$PENDING")）" || echo 無)"
  echo "nginx：site include $(site_has_include && echo 有 || echo 無)；$F_AUTH $([ -f "$F_AUTH" ] && echo 有 || echo 無)；$F_AUTHLOC $([ -f "$F_AUTHLOC" ] && echo 有 || echo 無)；A 波 include 行 $(grep -cF "$WAVE_MARK" "$NGINX_SITE" 2>/dev/null || echo 0) 次"
}

do_preflight() {
  local bad=0
  chk() { if eval "$2"; then echo "✅ $1"; else echo "❌ $1"; bad=1; fi; }
  chk "A 波 current 存在（$CUR）" "[ -f '$CUR/v4/front.php' ]"
  chk "v4 pool socket 存在（$FPM_SOCK）" "[ -S '$FPM_SOCK' ]"
  chk "pool 是含登入設定的版本（open_basedir 含 $TB_AUTH_ETC/ 與 $TB_AUTH_VAR/、session.save_path=$SESS_DIR）" \
      "grep -qF 'session.save_path] = $SESS_DIR' '$FPM_POOL_FILE' && grep -qE 'open_basedir\] = .*$TB_AUTH_ETC/.*$TB_AUTH_VAR/' '$FPM_POOL_FILE'"
  chk "site 檔是實體檔且 A 波 include 行剛好 1 次" "[ -f '$NGINX_SITE' ] && [ ! -L '$NGINX_SITE' ] && [ \"\$(grep -cF '$WAVE_MARK' '$NGINX_SITE')\" = 1 ]"
  chk "群組 $KEY_OLD_GROUP、使用者 $FPM_USER 存在" "getent group '$KEY_OLD_GROUP' >/dev/null && id '$FPM_USER' >/dev/null 2>&1"
  chk "舊站金鑰目錄 $(dirname "$KEY_OLD") 存在" "[ -d '$(dirname "$KEY_OLD")' ]"
  chk "舊站 web 目錄 $(dirname "$JSP") 存在" "[ -d '$(dirname "$JSP")' ]"
  chk "金鑰狀態是 none 或 pair（不是只有一份）" "case \$(keys_state) in none|pair) true;; *) false;; esac"
  chk "nginx -t 現在就通過" "$NGINX_TEST_CMD 2>/dev/null"
  chk "沒有上次留下的 reload 待確認標記（$PENDING）" "[ ! -e '$PENDING' ]"
  echo "── 目前狀態"; do_status
  [ $bad = 0 ] || die "preflight 有 ❌，不要往下做"
  say "preflight 全過"
}

case $ACTION in
  preflight) do_preflight ;;
  keys) do_keys ;;
  dirs) do_dirs ;;
  oldsite) do_oldsite ;;
  nginx) do_nginx ;;
  off-nginx) do_off_nginx ;;
  off-oldsite) do_off_oldsite ;;
  off-keys) do_off_keys ;;
  off-sessions) do_off_sessions ;;
  rollback-check) do_rollback_check ;;
  status) do_status ;;
  *) die "不認得的動作：$ACTION" ;;
esac
