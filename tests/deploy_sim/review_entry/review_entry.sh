#!/usr/bin/env bash
# bruno-lab 隔離測試入口（v4 登入）：用「同一支」正式站部署腳本架在 192.168.194.22:8097，給審查者桌機／手機實測。
#   sudo bash review_entry.sh up <解開的 repo 目錄> <tar> <sha12>     架起來（A 波 code＋fpm＋nginx-pre → 登入 dirs／oldsite／nginx）
#   sudo bash review_entry.sh status
#   sudo bash review_entry.sh down                                  全部拆掉（程式、pool、site、snippets、/opt/tbv4review）
# 不碰：測試站 8093／80 的 nginx 與程式、舊站 Tomcat 的任何 JSP（含小薇驗收中的五支）、測試站金鑰（只讀）。
set -uo pipefail
D=/opt/tbv4review
SITE=/etc/nginx/sites-enabled/tbv4review
HERE=$(cd "$(dirname "$0")" && pwd)
case ${1:-} in
  up)
    R=$2 TAR=$3 SHA=$4
    [ -e "$D" ] && { echo "$D 已存在（先 down）"; exit 1; }
    mkdir -p "$D/ROOT/web" && chown -R tomcat:tomcat "$D/ROOT"
    cp "$HERE/env_wave.sh" "$HERE/env_login.sh" "$HERE/review_entry.sh" "$HERE/tbv4review.site" "$D/"
    cp -a "$R" "$D/repo"
    cp "$TAR" "$D/"
    cp "$HERE/tbv4review.site" "$SITE"
    if ! nginx -t 2>/dev/null; then rm -f "$SITE"; echo "nginx -t 失敗，已撤回"; exit 1; fi
    systemctl reload nginx; sleep 2
    W="bash $D/repo/deploy/vm05_deploy_wave_a.sh"; L="bash $D/repo/deploy/vm05_deploy_login.sh"
    $W code --tar "$D/$(basename "$TAR")" --commit "$SHA" --env-file $D/env_wave.sh || exit 1
    $W fpm --env-file $D/env_wave.sh || exit 1
    $W nginx-pre --env-file $D/env_wave.sh || exit 1
    $L dirs --env-file $D/env_login.sh || exit 1
    $L oldsite --src "$D/repo/deploy/oldsite/web/v4sso.jsp" --env-file $D/env_login.sh || exit 1
    $L preflight --env-file $D/env_login.sh || exit 1
    $L nginx --env-file $D/env_login.sh || exit 1
    echo "── 入口回讀"
    for p in /chapter/JHN/3 /daily/ "/auth/login?next=/chapter/JHN/3" /web/login.jsp; do
      printf '%-34s %s\n' "$p" "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 15 "http://192.168.194.22:8097$p" | sed -E 's#st=[0-9a-f]{32}#st=<st>#')"
    done
    ;;
  status)
    bash $D/repo/deploy/vm05_deploy_login.sh status --env-file $D/env_login.sh
    ss -ltn | grep ':8097 ' || echo "8097 沒在聽"
    ;;
  down)
    [ -d "$D" ] && bash $D/repo/deploy/vm05_deploy_login.sh off-nginx --env-file $D/env_login.sh
    [ -d "$D" ] && bash $D/repo/deploy/vm05_deploy_wave_a.sh uninstall --purge-code --env-file $D/env_wave.sh
    rm -f "$SITE" /etc/nginx/snippets/tbv4review_*
    if nginx -t 2>/dev/null; then systemctl reload nginx; else echo "⚠️ nginx -t 失敗，請人工看"; fi
    rm -rf "$D"
    sleep 2
    echo "8097：$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 http://192.168.194.22:8097/ || true)（000＝已關）"
    ls /etc/php/8.5/fpm/pool.d/
    ;;
  *) sed -n '2,6p' "$0"; exit 2 ;;
esac
