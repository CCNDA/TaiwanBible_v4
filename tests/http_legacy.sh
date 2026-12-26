#!/usr/bin/env bash
# 整合測試：真的打 nginx（bruno-lab 127.0.0.1:8093）。bash tests/http_legacy.sh [v4 分流網址] [舊站直連網址]
#   301 列：狀態 301、Location 完全相同，跟過去（去掉 #錨點）要 200
#   old 列：狀態碼要和「同一個請求直接打舊站」相同，而且不是轉到新目錄
#   另驗新目錄頁本身的 200／404
set -u
BASE=${1:-http://127.0.0.1:8093}
OLD=${2:-http://127.0.0.1:8080}
OLDHOST=taiwanbible.ps194.net
DIR=$(cd "$(dirname "$0")" && pwd)
pass=0; fail=0

req() { # method url [host] → 印「狀態碼<TAB>Location」
  local m=$1 u=$2 h=${3:-} hdr
  local args=(-s -o /dev/null -D - --max-time 20)
  [ -n "$h" ] && args+=(-H "Host: $h")
  case $m in
    POST) args+=(-X POST --data 'x=1') ;;
    HEAD) args+=(-I) ;;
  esac
  hdr=$(curl "${args[@]}" "$u" | tr -d '\r')
  printf '%s\t%s\n' "$(printf '%s\n' "$hdr" | awk 'NR==1{print $2}')" "$(printf '%s\n' "$hdr" | awk -F': ' 'tolower($1)=="location"{print $2; exit}')"
}

while IFS=$'\t' read -r method uri expect note; do
  case "$method" in ''|\#*|method) continue ;; esac
  IFS=$'\t' read -r code loc < <(req "$method" "$BASE$uri")
  if [[ $expect == 301\ * ]]; then
    want=${expect#301 }
    if [ "$code" = 301 ] && [ "$loc" = "$want" ]; then
      fcode=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$BASE${want%%#*}")
      if [ "$fcode" = 200 ]; then r=PASS; else r=FAIL; loc="$loc（落地 $fcode）"; fi
    else r=FAIL; fi
    got="$code $loc"
  else
    IFS=$'\t' read -r ocode oloc < <(req "$method" "$OLD$uri" "$OLDHOST")
    if [ "$code" = "$ocode" ] && [[ ! $loc =~ ^/(chapter|verse|daily)/ ]]; then r=PASS; else r=FAIL; fi
    got="old：v4 分流 $code，舊站直連 $ocode"
  fi
  [ $r = PASS ] && pass=$((pass+1)) || fail=$((fail+1))
  printf '%s %-4s %-72s → %s%s\n' "$r" "$method" "$uri" "$got" "$([ $r = FAIL ] && echo "（預期 $expect）")"
done < "$DIR/legacy_cases.tsv"

# 新目錄頁
for t in "200 /chapter/JHN/3" "200 /chapter/JHN/3?v=NCV" "404 /chapter/JHN/22" "404 /chapter/jhn/3" \
         "200 /verse/JHN/3/16" "404 /verse/JHN/3/99" "200 /daily/" "200 /daily/2026-12-26" "404 /daily/2025-02-29" \
         "404 /v4/pages/chapter.php" "404 /v4/inc/routes.php" "405POST /chapter/JHN/3"; do
  want=${t%% *}; path=${t#* }
  if [ "$want" = 405POST ]; then want=405; c=$(curl -s -o /dev/null -w '%{http_code}' -X POST --data x=1 "$BASE$path")
  else c=$(curl -s -o /dev/null -w '%{http_code}' "$BASE$path"); fi
  [ "$c" = "$want" ] && { r=PASS; pass=$((pass+1)); } || { r=FAIL; fail=$((fail+1)); }
  printf '%s PAGE %-30s → %s（預期 %s）\n' "$r" "$path" "$c" "$want"
done

echo; echo "合計 $((pass+fail)) 項：通過 $pass、失敗 $fail"
[ $fail = 0 ]
