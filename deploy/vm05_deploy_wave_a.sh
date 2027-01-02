#!/usr/bin/env bash
# v4 A 波部署腳本（vm05 正式主機用；bruno-lab 用 --env-file 指到模擬環境）。小布 2026-12-26，票 1221672383170955。
# 可重複執行（idempotent）：每個動作先算「應該長怎樣」，跟主機現況相同就什麼都不做、不 reload。
# 每一步改檔前都先備份到 $BACKUP_ROOT/<時間>-<動作>/，nginx -t 或 php-fpm -t 失敗就自動還原該步全部檔案。
#
# 用法（root 執行；vm05 上是 sudo bash …）：
#   code   --tar <git archive 的 .tar.gz> --commit <完整或前 12 碼 sha> [--sha256 <tar 的 sha256>]
#          程式放到 $TB_ROOT/releases/<sha12>，root 擁有、目錄 755、檔案 644，current 連結切過去
#   fpm    寫 php-fpm pool（$FPM_POOL_FILE）：pm.max_children 8、只聽 unix socket，-t 通過才 reload
#   nginx-pre   nginx 第一段：新目錄 /chapter/ /verse/ /daily/、/assets/、/__tb_old（舊網址【不】轉）
#   nginx-live  nginx 第二段：再加舊網址 include（A 波上線那一刻才跑；熊哥按鈕後）
#   uninstall   拿掉 nginx 全部（site 裡那一行＋snippets）與 pool；程式目錄保留（--purge-code 才刪）
#   switch-release <sha12|previous>  current 切到另一個已放好的版本
#   status      印目前狀態，不改任何東西
# 共通選項：--env-file <檔>（覆寫下面的預設值，模擬環境用）、--dry-run（只印會改什麼）、--skip-db-check
#
# 回滾：deploy/vm05_rollback_wave_a.sh（呼叫本腳本的 nginx-pre／uninstall／switch-release）。
set -euo pipefail
umask 022

# ── 預設值＝vm05 正式主機 ───────────────────────────────────────────
TB_ROOT=/var/www/tb-v4
PHP_VER=8.3
FPM_POOL_FILE=/etc/php/8.3/fpm/pool.d/tbv4.conf
FPM_SOCK=/run/php/php8.3-fpm-tbv4.sock
FPM_USER=www-data
TB_AUTH_ETC=/etc/taiwanbible-v4          # v4 登入金鑰目錄（vm05_deploy_login.sh keys 建）
TB_AUTH_VAR=/var/lib/tbv4               # nonce 與 session 目錄（vm05_deploy_login.sh dirs 建）
FPM_TEST_CMD="php-fpm8.3 -t"
FPM_RELOAD_CMD="systemctl reload php8.3-fpm"
NGINX_SITE=/etc/nginx/sites-enabled/taiwanbible.com
# 插入點：site 檔裡唯一一行 server_name taiwanbible.com;（12/26 唯讀實查在第 105 行、只出現一次）
NGINX_ANCHOR_RE='^[[:space:]]*server_name[[:space:]]+taiwanbible\.com[[:space:]]*;'
SNIPPET_DIR=/etc/nginx/snippets
SNIP_PREFIX=tbv4
TB_ENV_VALUE=prod
OLD_UPSTREAM=http://127.0.0.1:8080
OLD_HOST=taiwanbible.com
NGINX_TEST_CMD="nginx -t"
NGINX_RELOAD_CMD="systemctl reload nginx"
NGINX_DUMP_CMD="nginx -T"
BACKUP_ROOT=/root/bruno_backups/tbv4_wave_a
DB_CHECK_CMD='runuser -u www-data -- mariadb jackpu_main -N -e "SELECT COUNT(*) FROM cniv_book"'
DB_CHECK_EXPECT=66
TICKET=1221672383170955

ACTION=${1:-}; [ $# -gt 0 ] && shift
TAR=""; COMMIT=""; TAR_SHA=""; DRY=0; SKIP_DB=0; PURGE=0; REL_ARG=""; ENV_FILE=""
while [ $# -gt 0 ]; do
  case $1 in
    --tar) TAR=$2; shift 2 ;;
    --commit) COMMIT=$2; shift 2 ;;
    --sha256) TAR_SHA=$2; shift 2 ;;
    --env-file) ENV_FILE=$2; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    --skip-db-check) SKIP_DB=1; shift ;;
    --purge-code) PURGE=1; shift ;;
    -*) echo "不認得的選項：$1" >&2; exit 2 ;;
    *) REL_ARG=$1; shift ;;
  esac
done
if [ -n "$ENV_FILE" ]; then
  # shellcheck disable=SC1090
  . "$ENV_FILE"
fi

P=$SNIP_PREFIX
F_FRONT=$SNIPPET_DIR/${P}_front.conf
F_HANDLER=$SNIPPET_DIR/${P}_legacy_handler.conf
F_LEGACY=$SNIPPET_DIR/${P}_legacy_locations.conf
F_WAVE=$SNIPPET_DIR/${P}_wave_a.conf
MARK="# ${P}-wave-a managed by vm05_deploy_wave_a.sh（票 $TICKET）"
INCLUDE_LINE="    include $F_WAVE;  $MARK"
CUR=$TB_ROOT/current
HIST=$TB_ROOT/.release_history

die() { echo "❌ $*" >&2; exit 1; }
say() { echo "▸ $*"; }
[ "$(id -u)" = 0 ] || die "要用 root 執行（sudo bash $0 …）"
[ -n "$ACTION" ] || { sed -n '2,20p' "$0"; exit 2; }

mkdir -p "$BACKUP_ROOT"; chmod 700 "$BACKUP_ROOT"
exec 9>"$BACKUP_ROOT/.lock"
flock -n 9 || die "另一個部署正在跑（$BACKUP_ROOT/.lock）"
LOG=$BACKUP_ROOT/deploy.log
logline() { printf '%s\t%s\t%s\n' "$(date '+%F %T%z')" "$ACTION" "$*" >> "$LOG"; }

# ── 備份／還原（以「一步」為單位）────────────────────────────────
BK=""
bk_begin() {
  BK=$BACKUP_ROOT/$(date +%Y%m%d-%H%M%S)-$1-$$
  mkdir -p "$BK"; : > "$BK/MANIFEST"
}
bk() { # bk <路徑>：記下改前狀態（存在就複製，不存在記 absent）；同一步重複記只算第一次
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

# ── 共用 ───────────────────────────────────────────────────────────
write_if_diff() { # write_if_diff <目標> <內容檔> → 0＝有改、1＝相同
  local dst=$1 src=$2
  if [ -f "$dst" ] && cmp -s "$dst" "$src"; then return 1; fi
  [ $DRY = 1 ] && { say "(dry-run) 會改 $dst"; return 0; }
  bk "$dst"
  install -m 644 -o root -g root "$src" "$dst"
  return 0
}
remove_if_present() { # 0＝有刪
  local f=$1
  [ -e "$f" ] || return 1
  [ $DRY = 1 ] && { say "(dry-run) 會刪 $f"; return 0; }
  bk "$f"; rm -f "$f"; return 0
}
TMPD=$(mktemp -d); trap 'rm -rf "$TMPD"' EXIT

render() { # render <草稿檔> → stdout：把正式站寫死的路徑換成本環境的值
  sed -e "s#/var/www/tb-v4/current#$CUR#g" \
      -e "s#unix:/run/php/php8\.3-fpm\(-tbv4\)\{0,1\}\.sock#unix:$FPM_SOCK#g" \
      -e "s#fastcgi_param TB_ENV prod;#fastcgi_param TB_ENV $TB_ENV_VALUE;#g" \
      -e "s#include snippets/tbv4_front\.conf;#include $F_FRONT;#g" \
      -e "s#include snippets/tbv4_legacy_handler\.conf;#include $F_HANDLER;#g" \
      -e "s#proxy_pass http://127\.0\.0\.1:8080\$request_uri;#proxy_pass $OLD_UPSTREAM\$request_uri;#g" \
      -e "s#proxy_set_header Host taiwanbible\.com;#proxy_set_header Host $OLD_HOST;#g" \
      -e '/^# include .*tbv4_legacy_locations\.conf;/d' \
      "$1"
}

nginx_apply() { # nginx -t 通過才 reload；失敗就還原這一步並再驗一次
  if [ $DRY = 1 ]; then say "(dry-run) 不跑 nginx -t／reload"; return 0; fi
  if $NGINX_TEST_CMD 2>"$TMPD/nt.err"; then
    $NGINX_RELOAD_CMD
    sleep 2   # reload 是非同步的：舊 worker 處理完手上的連線才換，馬上驗會打到舊設定
    say "nginx -t 通過，已 reload"
    logline "nginx reload ok（備份 $BK）"
  else
    sed 's/^/   /' "$TMPD/nt.err" >&2
    bk_restore
    if $NGINX_TEST_CMD 2>/dev/null; then say "還原後 nginx -t 通過（沒有 reload，線上設定未變）"
    else echo "⚠️ 還原後 nginx -t 仍失敗——問題不在本腳本改的檔，請人工檢查" >&2; fi
    logline "nginx -t FAIL → 已還原（備份 $BK）"
    die "nginx -t 失敗，已自動還原"
  fi
}

fpm_apply() {
  if [ $DRY = 1 ]; then say "(dry-run) 不跑 php-fpm -t／reload"; return 0; fi
  if $FPM_TEST_CMD 2>"$TMPD/ft.err"; then
    if $FPM_RELOAD_CMD; then say "php-fpm -t 通過，已 reload"; logline "fpm reload ok（備份 $BK）"; return 0; fi
    echo "⚠️ php-fpm reload 失敗，還原" >&2
  else
    sed 's/^/   /' "$TMPD/ft.err" >&2
  fi
  bk_restore
  $FPM_TEST_CMD 2>/dev/null && $FPM_RELOAD_CMD || true
  logline "fpm FAIL → 已還原（備份 $BK）"
  die "php-fpm 設定測試或 reload 失敗，已自動還原"
}

site_has_include() { grep -qF "$MARK" "$NGINX_SITE"; }

site_add_include() { # 在唯一的錨點行之後插一行 include；錨點不是剛好一行就停
  site_has_include && return 1
  local cnt
  cnt=$(grep -cE "$NGINX_ANCHOR_RE" "$NGINX_SITE" || true)
  [ "$cnt" = 1 ] || die "插入點（$NGINX_ANCHOR_RE）在 $NGINX_SITE 出現 $cnt 次，不是 1 次，停下來不動"
  [ $DRY = 1 ] && { say "(dry-run) 會在 $NGINX_SITE 錨點後插 include"; return 0; }
  bk "$NGINX_SITE"
  awk -v re="$NGINX_ANCHOR_RE" -v line="$INCLUDE_LINE" '{print} $0 ~ re {print line}' "$NGINX_SITE" > "$TMPD/site.new"
  cat "$TMPD/site.new" > "$NGINX_SITE"   # 用 cat > 保留原檔擁有者與權限（實體檔，不是捷徑）
  return 0
}
site_remove_include() {
  site_has_include || return 1
  [ $DRY = 1 ] && { say "(dry-run) 會從 $NGINX_SITE 拿掉 include"; return 0; }
  bk "$NGINX_SITE"
  grep -vF "$MARK" "$NGINX_SITE" > "$TMPD/site.new" || true
  cat "$TMPD/site.new" > "$NGINX_SITE"
  return 0
}

preflight_nginx() {
  [ -f "$NGINX_SITE" ] || die "找不到 $NGINX_SITE"
  [ -L "$NGINX_SITE" ] && die "$NGINX_SITE 是捷徑；vm05 生效的是實體檔，請確認 NGINX_SITE 設對"
  [ -f "$CUR/v4/front.php" ] || die "$CUR/v4/front.php 不存在，先跑 code"
  [ -S "$FPM_SOCK" ] || die "php-fpm socket $FPM_SOCK 不存在，先跑 fpm"
  # 新路徑不可已被同一個 server 的設定佔用：查 site 檔本身＋它 include 的檔（本腳本自己管的 ${P}_*.conf 除外）
  local files=("$NGINX_SITE") inc g
  while IFS= read -r inc; do
    [[ $inc == /* ]] || inc=/etc/nginx/$inc
    for g in $inc; do [ -f "$g" ] && [[ $g != "$SNIPPET_DIR/${P}_"* ]] && files+=("$g"); done
  done < <(sed -nE 's/^[[:space:]]*include[[:space:]]+([^;[:space:]]+);.*/\1/p' "$NGINX_SITE")
  if grep -HnE '^[[:space:]]*location[[:space:]]+(=|\^~|~\*?)?[[:space:]]*"?\^?/(chapter|verse|daily|assets|__tb_old)([/" {]|$)' "${files[@]}" > "$TMPD/conflict"; then
    cat "$TMPD/conflict" >&2; die "上面這些 location 已存在於同一個 server 的設定，會跟 v4 衝突"
  fi
  if [ $SKIP_DB = 0 ]; then
    local got
    got=$(eval "$DB_CHECK_CMD" 2>/dev/null | tr -d '[:space:]' || true)
    [ "$got" = "$DB_CHECK_EXPECT" ] || die "DB 檢查（$DB_CHECK_CMD）回「$got」不是 $DB_CHECK_EXPECT：www-data 讀不到經卷表，先做 deploy/db 那份 GRANT（或 --skip-db-check）"
  fi
}

# r2（2027-01-02）：第二段每個 location = <舊路徑> 都會蓋過同一個 server 裡命中同一路徑的 regex location（nginx 先比 =）。
# 正式站有用 regex location 做的止血（例：snippets/tb-sqlinc-1230.conf 讓 /m/bible/bibleVerseTool.jsp 回 503），
# 照上會讓那些請求改走 legacy.php／__tb_old 直送 Tomcat，等於靜靜拆掉止血。所以逐一比對，有任何命中就停。
legacy_conflicts() {
  command -v python3 >/dev/null || die "找不到 python3，無法檢查舊路徑與既有 location 是否衝突"
  # r3：設定用斷詞方式讀（單／雙引號、{ 換行、註解都認得），include 由 Python 遞迴展開；^~ 與一般前綴（/ 除外）也比對
  if ! python3 - "$TMPD/legacy" "$NGINX_SITE" "$SNIPPET_DIR/${P}_" "${NGINX_CONF_ROOT:-/etc/nginx}" > "$TMPD/legacy_conflict" 2>&1 <<'PY'
import glob, os, re, sys
legacy, site, managed, root = sys.argv[1:5]

def statements(text):
    """照 nginx 的斷詞規則切成 (行號, [字詞…], 結尾符號)；結尾符號是 ; 或 { 或 }。"""
    i, line, words, start, n = 0, 1, [], 0, len(text)
    while i < n:
        c = text[i]
        if c == '\n': line += 1; i += 1; continue
        if c.isspace(): i += 1; continue
        if c == '#':
            while i < n and text[i] != '\n': i += 1
            continue
        if c in ';{}':
            yield (start or line), words, c
            words, start, i = [], 0, i + 1
            continue
        if not words: start = line
        quote = c if c in '"\'' else ''
        if quote: i += 1
        out = ''
        while True:
            if i >= n: raise ValueError(f'第 {line} 行附近：字詞或引號沒有結束')
            c = text[i]
            if c == '\\' and i + 1 < n:
                out += text[i + 1] if text[i + 1] in '"\'\\' else text[i:i + 2]
                i += 2; continue
            if quote and c == quote: i += 1; break
            if not quote and (c.isspace() or c == ';' or (c == '{' and not out.endswith('$'))): break
            if c == '\n': line += 1
            out += c; i += 1
        words.append(out)
    if words: raise ValueError('檔尾的指令沒有結束')

paths = [w[2] for _, w, e in statements(open(legacy, encoding='utf-8').read()) if e == '{' and w[:2] == ['location', '=']]
if not paths:
    print('舊網址清單裡沒有任何 location =（清單壞了？）'); sys.exit(1)
bad, seen = 0, set()

def scan(f):
    global bad
    real = os.path.realpath(f)
    if real in seen: return
    seen.add(real)
    try:
        stmts = list(statements(open(f, encoding='utf-8', errors='replace').read()))
    except (OSError, ValueError) as e:
        print(f'{f}: 讀不到或讀不懂（保守當成衝突）：{e}'); bad += 1; return
    for n, w, end in stmts:
        if end == ';' and w[:1] == ['include'] and len(w) == 2:
            pat = w[1] if w[1].startswith('/') else root + '/' + w[1]
            hits = sorted(glob.glob(pat))
            if not hits and not re.search(r'[*?\[]', pat):
                print(f'{f}:{n}: include 的檔不存在（保守當成衝突）：{pat}'); bad += 1
            for g in hits:
                if os.path.isfile(g) and not g.startswith(managed): scan(g)
            continue
        if end != '{' or w[:1] != ['location'] or len(w) < 2: continue
        mod, pat = '', w[1]
        m = re.match(r'(~\*|~|\^~|=)(.*)$', pat, re.S)
        if m:
            mod, pat = m.group(1), m.group(2) or (w[2] if len(w) > 2 else '')
        if mod == '=' or pat.startswith('@') or (mod == '' and pat == '/'): continue
        if mod in ('~', '~*'):
            try:
                rx = re.compile(re.sub(r'\(\?<(?![=!])', '(?P<', pat), re.I if mod == '~*' else 0)  # PCRE (?<x>…) → Python 寫法
            except re.error:
                print(f'{f}:{n}: 無法解析這條 regex（保守當成衝突）：{pat[:100]}'); bad += 1; continue
            hit, kind = rx.search, 'regex'
        else:
            hit, kind = (lambda p, pre=pat: p.startswith(pre)), '前綴'
        for p in paths:
            if hit(p):
                print(f'{f}:{n}: {p} 目前由這條 {kind} location 處理：{" ".join(w)[:140]}'); bad += 1

scan(site)
print(f'共讀 {len(seen)} 個設定檔，衝突 {bad}')
sys.exit(1 if bad else 0)
PY
  then
    sed 's/^/   /' "$TMPD/legacy_conflict" >&2
    die "第二段的舊路徑會蓋過上面這些既有 location（可能是止血或下架規則）；先把該條規則改 hold（docs/redirects.tsv）或拆掉止血，再跑 nginx-live"
  fi
}

# 第一段／第二段的「應該長怎樣」
build_nginx_files() { # build_nginx_files pre|live → $TMPD/{front,handler,legacy,wave}
  local stage=$1 D=$CUR/deploy/nginx
  [ -f "$D/prod/tbv4_prod_locations.DRAFT.conf" ] || die "目前版本沒有 deploy/nginx/prod 草稿：$D"
  render "$D/prod/tbv4_front.conf.DRAFT" > "$TMPD/front"
  render "$D/prod/tbv4_prod_locations.DRAFT.conf" > "$TMPD/wave"
  if [ "$stage" = live ]; then
    render "$D/prod/tbv4_legacy_handler.conf.DRAFT" > "$TMPD/handler"
    render "$D/tbv4_legacy_locations.conf" > "$TMPD/legacy"
    printf '\n# ── 第二段（A 波上線）：舊網址交給 legacy.php ──\ninclude %s;\n' "$F_LEGACY" >> "$TMPD/wave"
    grep -q 'include snippets/' "$TMPD/legacy" && die "舊網址清單裡還有沒換掉的相對 include"
    legacy_conflicts   # r2：舊路徑用 location = 精確比對，會蓋過同一個 server 既有的 regex location（例：SQL 注入止血 503），有就停
  fi
  # 換完不可殘留正式站寫死、但本環境不同的值
  if [ "$CUR" != /var/www/tb-v4/current ] && grep -q '/var/www/tb-v4/current' "$TMPD"/front "$TMPD"/wave; then die "render 沒換乾淨（/var/www/tb-v4/current）"; fi
  grep -q 'include snippets/tbv4_' "$TMPD/wave" && die "render 沒換乾淨（相對 snippets include）"
  # 每個 fastcgi_pass 都要指到本環境的 pool socket（nginx -t 不檢查 socket 在不在，指錯只會在上線後 502）
  if grep -hE '^[[:space:]]*fastcgi_pass[[:space:]]' "$TMPD"/front "$TMPD"/handler 2>/dev/null | grep -v "fastcgi_pass unix:$FPM_SOCK;" | grep -q .; then die "render 後有 fastcgi_pass 不是 unix:$FPM_SOCK"; fi
  return 0
}

do_nginx() { # do_nginx pre|live
  local stage=$1 changed=0
  preflight_nginx
  build_nginx_files "$stage"
  bk_begin "nginx-$stage"
  write_if_diff "$F_FRONT" "$TMPD/front" && changed=1
  if [ "$stage" = live ]; then
    write_if_diff "$F_HANDLER" "$TMPD/handler" && changed=1
    write_if_diff "$F_LEGACY" "$TMPD/legacy" && changed=1
    write_if_diff "$F_WAVE" "$TMPD/wave" && changed=1      # 先放 handler／清單，最後才讓 wave 引用它們
  else
    write_if_diff "$F_WAVE" "$TMPD/wave" && changed=1      # 先拿掉引用，再刪檔
    remove_if_present "$F_LEGACY" && changed=1
    remove_if_present "$F_HANDLER" && changed=1
  fi
  site_add_include && changed=1
  if [ $changed = 0 ]; then say "nginx 第$([ "$stage" = live ] && echo 二 || echo 一)段已是目標狀態，沒有變更、不 reload"; rmdir "$BK" 2>/dev/null || rm -rf "$BK"; return 0; fi
  nginx_apply
  [ $DRY = 1 ] && return 0
  $NGINX_DUMP_CMD 2>/dev/null | grep -qF "include $F_WAVE;" || die "reload 後 nginx -T 看不到 $F_WAVE"
  if [ "$stage" = live ]; then $NGINX_DUMP_CMD 2>/dev/null | grep -q "^# configuration file $F_LEGACY" || die "reload 後 nginx -T 看不到 $F_LEGACY"
  else $NGINX_DUMP_CMD 2>/dev/null | grep -q "^# configuration file $F_LEGACY" && die "第一段不該載入 $F_LEGACY"; fi
  say "nginx -T 確認生效（備份 $BK）"
}

build_pool() {
  cat > "$TMPD/pool" <<EOF
; v4 A 波專用 pool —— 由 deploy/vm05_deploy_wave_a.sh 產生，不要手改（票 $TICKET）
; 只聽 unix socket；以 $FPM_USER 執行（MariaDB 帳號 www-data@localhost 走 unix_socket 認證，不需密碼）
[$P]
user = $FPM_USER
group = $FPM_USER
listen = $FPM_SOCK
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
pm.max_requests = 1000
request_terminate_timeout = 15s
catch_workers_output = yes
security.limit_extensions = .php
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 64M
php_admin_value[max_execution_time] = 10
; 會員登入（票 1221671980614421）：auth.php 要讀 $TB_AUTH_ETC/tbv4_tbt.key、寫 $TB_AUTH_VAR/tbt_nonce；session 放 $TB_AUTH_VAR/sessions
; （open_basedir 也管 session 檔；Ubuntu 的 sessionclean 只清 /var/lib/php/sessions，所以這個目錄由 PHP 自己的 gc 清）
php_admin_value[open_basedir] = $TB_ROOT/:/tmp/:$TB_AUTH_ETC/:$TB_AUTH_VAR/
php_admin_value[session.save_path] = $TB_AUTH_VAR/sessions
php_admin_value[session.gc_maxlifetime] = 3600
php_admin_value[session.gc_probability] = 1
php_admin_value[session.gc_divisor] = 100
php_admin_value[disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec
php_admin_flag[allow_url_fopen] = off
EOF
  grep -qE '^listen[[:space:]]*=[[:space:]]*/' "$TMPD/pool" || die "pool 的 listen 不是 unix socket 路徑"
}

do_fpm() {
  build_pool
  bk_begin fpm
  if ! write_if_diff "$FPM_POOL_FILE" "$TMPD/pool"; then
    say "pool 已是目標狀態，沒有變更、不 reload"; rm -rf "$BK"
    [ -S "$FPM_SOCK" ] || die "pool 檔對了但 $FPM_SOCK 不存在（php-fpm 沒在跑？）"
    return 0
  fi
  fpm_apply
  [ $DRY = 1 ] && return 0
  for _ in 1 2 3 4 5 6 7 8 9 10; do [ -S "$FPM_SOCK" ] && break; sleep 1; done
  [ -S "$FPM_SOCK" ] || { bk_restore; $FPM_RELOAD_CMD || true; die "reload 後 10 秒內 $FPM_SOCK 沒出現，已還原"; }
  say "socket 就緒：$(stat -c '%U:%G %a' "$FPM_SOCK") $FPM_SOCK"
}

switch_current() { # switch_current <releases/xxx 的 sha12>
  local c=$1 target="releases/$1" now=""
  [ -f "$TB_ROOT/$target/v4/front.php" ] || die "$TB_ROOT/$target 不是完整版本"
  [ -L "$CUR" ] && now=$(readlink "$CUR")
  if [ "$now" = "$target" ]; then say "current 已指向 $target"; return 1; fi
  [ $DRY = 1 ] && { say "(dry-run) current：${now:-（無）} → $target"; return 0; }
  bk "$CUR"
  ln -sfn "$target" "$TB_ROOT/.current.tmp"
  mv -Tf "$TB_ROOT/.current.tmp" "$CUR"
  printf '%s\t%s\t%s\n' "$(date '+%F %T')" "${now#releases/}" "$c" >> "$HIST"
  say "current：${now:-（無）} → $target"
  logline "current ${now:-none} -> $target"
  return 0
}

after_switch() { # 換版後：pool 在就 reload（清 opcache 與 realpath 快取），nginx 片段若與新版不同就提醒
  if [ -f "$FPM_POOL_FILE" ] && [ $DRY = 0 ]; then $FPM_RELOAD_CMD && say "已 reload php-fpm（換版）"; fi
  if [ -f "$F_WAVE" ]; then
    local stage=pre; [ -f "$F_LEGACY" ] && stage=live
    build_nginx_files "$stage"
    if ! cmp -s "$TMPD/wave" "$F_WAVE" || ! cmp -s "$TMPD/front" "$F_FRONT" || { [ $stage = live ] && ! cmp -s "$TMPD/legacy" "$F_LEGACY"; }; then
      echo "⚠️ 新版本的 nginx 片段與線上不同，請再跑一次 nginx-$stage" >&2
    fi
  fi
}

do_code() {
  [ -n "$TAR" ] && [ -f "$TAR" ] || die "要給 --tar <git archive 的 .tar.gz>"
  [[ "$COMMIT" =~ ^[0-9a-f]{12,40}$ ]] || die "要給 --commit <sha，至少 12 碼小寫十六進位>"
  local c=${COMMIT:0:12} rel=$TB_ROOT/releases/${COMMIT:0:12}
  if [ -n "$TAR_SHA" ]; then [ "$(sha256sum "$TAR" | cut -d' ' -f1)" = "$TAR_SHA" ] || die "tar 的 sha256 不符"; fi
  mkdir -p "$TB_ROOT/releases"; chmod 755 "$TB_ROOT" "$TB_ROOT/releases"
  if [ -d "$rel" ]; then
    (cd "$rel" && sha256sum --quiet -c .tbv4_manifest.sha256) || die "$rel 已存在但內容與當初放的不同（被改過？），停下來"
    say "版本 $c 已放好且內容未變"
  else
    [ $DRY = 1 ] && { say "(dry-run) 會解開到 $rel"; return 0; }
    local tmp=$TB_ROOT/releases/.tmp-$c-$$
    rm -rf "$tmp"; mkdir "$tmp"
    tar -xzf "$TAR" -C "$tmp" --no-same-owner --no-same-permissions
    [ -f "$tmp/v4/front.php" ] && [ -f "$tmp/v4/legacy.php" ] || { rm -rf "$tmp"; die "tar 裡沒有 v4/front.php、v4/legacy.php（要用 git archive 產、不要加 --prefix）"; }
    find "$tmp" -name '*.bak-*' -delete
    chown -R root:root "$tmp"
    find "$tmp" -type d -exec chmod 755 {} +
    find "$tmp" -type f -exec chmod 644 {} +
    chmod 755 "$tmp"/deploy/*.sh 2>/dev/null || true
    (cd "$tmp" && find . -type f ! -name .tbv4_manifest.sha256 -print0 | sort -z | xargs -0 sha256sum > .tbv4_manifest.sha256)
    printf '%s\n' "$COMMIT" > "$tmp/.tbv4_commit"
    mv -T "$tmp" "$rel"
    say "已放好 $rel（$(wc -l < "$rel/.tbv4_manifest.sha256") 個檔）"
    logline "release $c placed"
  fi
  # 語法檢查（有 php 指令才做；正式站 8.3 可能只有 fpm 沒有 cli）
  local php; php=$(command -v "php$PHP_VER" || command -v php || true)
  if [ -n "$php" ]; then
    local bad=0 f
    while IFS= read -r -d '' f; do "$php" -l "$f" >/dev/null 2>&1 || { echo "語法錯：$f" >&2; bad=1; }; done < <(find "$rel/v4" -name '*.php' -print0)
    [ $bad = 0 ] || die "php -l 有錯，不切換 current"
    say "php -l 全過（$("$php" -r 'echo PHP_VERSION;')）"
  else say "沒有 php CLI，略過 php -l"; fi
  bk_begin code
  if switch_current "$c"; then after_switch; else rm -rf "$BK"; fi
}

do_switch() {
  local c=$REL_ARG
  [ -n "$c" ] || die "要給 sha12 或 previous"
  if [ "$c" = previous ]; then
    [ -f "$HIST" ] || die "沒有換版紀錄"
    c=$(tail -1 "$HIST" | cut -f2)
    [ -n "$c" ] || die "上一個版本是空的（第一次部署），要回到沒有 v4 請用 uninstall"
  fi
  bk_begin switch
  if switch_current "$c"; then after_switch; else rm -rf "$BK"; fi
}

do_uninstall() {
  local changed=0
  bk_begin uninstall
  site_remove_include && changed=1
  remove_if_present "$F_WAVE" && changed=1
  remove_if_present "$F_LEGACY" && changed=1
  remove_if_present "$F_HANDLER" && changed=1
  remove_if_present "$F_FRONT" && changed=1
  if [ $changed = 1 ]; then nginx_apply; else say "nginx 沒有 v4 設定"; rm -rf "$BK"; fi
  if [ $DRY = 0 ] && $NGINX_DUMP_CMD 2>/dev/null | grep -q "${P}_"; then die "nginx -T 仍看得到 ${P}_ 設定"; fi
  # nginx 先拿掉、再停 pool（反過來會有一段時間 502）
  local BK_NGINX=$BK
  bk_begin uninstall-fpm
  if remove_if_present "$FPM_POOL_FILE"; then fpm_apply; else say "沒有 v4 pool"; rm -rf "$BK"; fi
  if [ $PURGE = 1 ] && [ -d "$TB_ROOT" ]; then
    [ $DRY = 1 ] && say "(dry-run) 會刪 $TB_ROOT" || { tar -czf "$BK_NGINX/tb-v4-root.tar.gz" -C "$(dirname "$TB_ROOT")" "$(basename "$TB_ROOT")"; rm -rf "$TB_ROOT"; say "已刪 $TB_ROOT（打包在 $BK_NGINX）"; }
  fi
  if [ -f "$BACKUP_ROOT/ORIGINAL_site.conf" ] && [ $DRY = 0 ]; then
    if cmp -s "$BACKUP_ROOT/ORIGINAL_site.conf" "$NGINX_SITE"; then say "site 檔與第一次部署前逐位元組相同"
    else echo "ℹ️ site 檔與第一次部署前差 $(diff "$BACKUP_ROOT/ORIGINAL_site.conf" "$NGINX_SITE" | grep -c '^[<>]') 行（多半是之後別的修改，請人工看 diff $BACKUP_ROOT/ORIGINAL_site.conf $NGINX_SITE）"; fi
  fi
  logline "uninstall done"
}

do_status() {
  echo "current：$(readlink "$CUR" 2>/dev/null || echo 無)"
  echo "releases：$(ls "$TB_ROOT/releases" 2>/dev/null | grep -v '^\.' | tr '\n' ' ')"
  echo "pool：$([ -f "$FPM_POOL_FILE" ] && echo "有 $FPM_POOL_FILE" || echo 無)；socket：$([ -S "$FPM_SOCK" ] && echo 有 || echo 無)"
  local st=無; [ -f "$F_WAVE" ] && st=第一段; [ -f "$F_LEGACY" ] && st=第二段
  echo "nginx：$st；site include：$(site_has_include && echo 有 || echo 無)"
}

# 第一次動 site 檔之前留一份原檔（回滾時拿來比對）
if [ ! -f "$BACKUP_ROOT/ORIGINAL_site.conf" ] && [ -f "$NGINX_SITE" ] && [ $DRY = 0 ] && [ "$ACTION" != status ]; then
  site_has_include || cp -a "$NGINX_SITE" "$BACKUP_ROOT/ORIGINAL_site.conf"
fi

case $ACTION in
  code) do_code ;;
  fpm) do_fpm ;;
  nginx-pre) do_nginx pre ;;
  nginx-live) do_nginx live ;;
  uninstall) do_uninstall ;;
  switch-release) do_switch ;;
  status) do_status ;;
  *) die "不認得的動作：$ACTION（code／fpm／nginx-pre／nginx-live／uninstall／switch-release／status）" ;;
esac
