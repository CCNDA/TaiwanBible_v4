#!/usr/bin/env bash
# v4 A 波回滾（vm05；bruno-lab 模擬用 --env-file）。小布 2026-12-26，票 1221672383170955。
# 全部委派給 vm05_deploy_wave_a.sh（同一套備份、nginx -t 失敗自動還原、可重複執行）。
#
#   sudo bash vm05_rollback_wave_a.sh --to pre        舊網址不再轉（拿掉第二段），新目錄頁照常
#   sudo bash vm05_rollback_wave_a.sh --to none       整個拿掉：site 檔那一行、snippets、php-fpm pool；程式目錄留著
#   sudo bash vm05_rollback_wave_a.sh --to none --purge-code   連 /var/www/tb-v4 一起刪（先打包進備份）
#   sudo bash vm05_rollback_wave_a.sh --release previous|<sha12> 程式換回上一版（nginx／pool 不動）
# 其餘選項（--env-file、--dry-run）原樣傳給部署腳本。
#
# 回滾後外部驗收（正式站）：
#   --to pre ：curl -sI 'https://taiwanbible.com/web/bible/readChapter.jsp?Book=43&Chapter=3' 不是 301 到 /chapter/
#   --to none：curl -sI https://taiwanbible.com/chapter/JHN/3 回到舊站的 404；/assets/app.css 不再是 v4 的檔
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
DEPLOY=$HERE/vm05_deploy_wave_a.sh
[ -f "$DEPLOY" ] || { echo "找不到 $DEPLOY" >&2; exit 1; }
TO=""; REL=""; PASS=()
while [ $# -gt 0 ]; do
  case $1 in
    --to) TO=$2; shift 2 ;;
    --release) REL=$2; shift 2 ;;
    --env-file) PASS+=("$1" "$2"); shift 2 ;;
    --dry-run|--purge-code) PASS+=("$1"); shift ;;
    *) echo "不認得的參數：$1" >&2; exit 2 ;;
  esac
done
if [ -n "$REL" ]; then exec bash "$DEPLOY" switch-release "$REL" "${PASS[@]}"; fi
case $TO in
  pre)  exec bash "$DEPLOY" nginx-pre --skip-db-check "${PASS[@]}" ;;   # 回滾不因 DB 檢查卡住
  none) exec bash "$DEPLOY" uninstall "${PASS[@]}" ;;
  *) sed -n '2,15p' "$0"; exit 2 ;;
esac
