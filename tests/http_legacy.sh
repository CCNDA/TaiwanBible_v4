#!/usr/bin/env bash
# 整合測試：真的打 nginx（bruno-lab 127.0.0.1:8093）。
#   bash tests/http_legacy.sh [v4 分流網址] [舊站直連網址] [案例檔...]
#   NO_V4=1：不測 /v4/ 預覽（正式主機版）。案例檔預設 tests/legacy_cases.tsv；擴充抽樣：tests/sample_cases.tsv（tools/gen_sample_cases.php 產生）
# 案例的 expect：
#   301 <新網址>  狀態 301、Location 完全相同，跟過去（去掉 #錨點）要 200
#   old           狀態碼要和「同一個請求直接打舊站」相同，而且不是轉到新目錄
#   200／404      新目錄頁本身的狀態碼；200 的頁另驗：測試站有 noindex、沒有 GA4、有 canonical、資源走 /assets/
# 最後另驗一組固定項目（新目錄寫法正規化、/assets/、/v4/ 預覽頁行為不變）。
set -u
BASE=${1:-http://127.0.0.1:8093}
OLD=${2:-http://127.0.0.1:8080}
OLDHOST=taiwanbible.ps194.net
DIR=$(cd "$(dirname "$0")" && pwd)
shift $(( $# < 2 ? $# : 2 ))
FILES=("$@"); [ ${#FILES[@]} -eq 0 ] && FILES=("$DIR/legacy_cases.tsv")
pass=0; fail=0
TMPB=$(mktemp); trap 'rm -f "$TMPB"' EXIT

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

page_ok() { # 已抓到 $TMPB 的 200 頁：測試站版面檢查，回空字串＝通過，否則回原因
  local why=""
  grep -q '<meta name="robots" content="noindex">' "$TMPB" || why+="沒有noindex "
  grep -q 'googletagmanager\|gtag(' "$TMPB" && why+="測試站出現GA4 "
  grep -q '<link rel="canonical" href="https://taiwanbible.com/' "$TMPB" || why+="沒有canonical "
  grep -q 'href="/assets/app.css' "$TMPB" || why+="資源不是/assets/ "
  grep -q '/v4/' "$TMPB" && why+="頁面出現/v4/ "
  printf '%s' "$why"
}

for f in "${FILES[@]}"; do
  while IFS=$'\t' read -r method uri expect note; do
    case "$method" in ''|\#*|method) continue ;; esac
    if [[ $expect == 301\ * ]]; then
      IFS=$'\t' read -r code loc < <(req "$method" "$BASE$uri")
      want=${expect#301 }
      if [ "$code" = 301 ] && [ "$loc" = "$want" ]; then
        fcode=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$BASE${want%%#*}")
        if [ "$fcode" = 200 ]; then r=PASS; else r=FAIL; loc="$loc（落地 $fcode）"; fi
      else r=FAIL; fi
      got="$code $loc"
    elif [ "$expect" = 200 ] || [ "$expect" = 404 ]; then
      code=$(curl -s -o "$TMPB" -w '%{http_code}' --max-time 20 "$BASE$uri")
      got=$code; r=FAIL
      if [ "$code" = "$expect" ]; then
        if [ "$code" = 200 ]; then why=$(page_ok); [ -z "$why" ] && r=PASS || got="$code $why"
        else grep -q '找不到這一頁' "$TMPB" && grep -q 'noindex' "$TMPB" && r=PASS || got="$code（不是站內 404 頁）"; fi
      fi
    else
      IFS=$'\t' read -r code loc < <(req "$method" "$BASE$uri")
      IFS=$'\t' read -r ocode oloc < <(req "$method" "$OLD$uri" "$OLDHOST")
      if [ "$code" = "$ocode" ] && [[ ! $loc =~ ^/(chapter|verse|daily)/ ]]; then r=PASS; else r=FAIL; fi
      got="old：v4 分流 $code，舊站直連 $ocode"
    fi
    [ $r = PASS ] && pass=$((pass+1)) || fail=$((fail+1))
    if [ $r = FAIL ] || [ -z "${QUIET:-}" ]; then
      printf '%s %-4s %-72s → %s%s\n' "$r" "$method" "$uri" "$got" "$([ $r = FAIL ] && echo "（預期 $expect）")"
    fi
  done < "$f"
done

# 固定項目：[預期] [路徑]；預期 301> 開頭＝301 到後面那個網址
for t in "200 /chapter/" "301>/chapter/JHN/3 /chapter/jhn/3" "301>/chapter/JHN/3 /chapter/43/3" "301>/chapter/JHN/3?v=NCV /chapter/43/3?v=NCV" \
         "301>/chapter/JHN/3 /chapter/JHN/3?v=UNV" "301>/chapter/JHN/3 /chapter/JHN/3?v=XYZ" "301>/chapter/JHN/3 /chapter/?b=43&c=3&v=UNV" \
         "301>/chapter/JHN/3?v=NCV /chapter/?b=JHN&c=3&v=NCV" "200 /chapter/?b=JHN&c=99" \
         "301>/verse/JHN/3/16 /verse/jhn/3/016" "301>/daily/2026-12-26 /daily/2026-12-26/" "301>/chapter/ /chapter" "301>/daily/ /daily" \
         "404 /chapter/JHN/22" "404 /verse/JHN/3/99" "404 /daily/2025-02-29" "404 /daily/1999-12-31" "200 /daily/" "200 /daily/2024-02-29" \
         "200 /verse/JHN/3/16/en" "200 /assets/app.css" "200 /assets/logo_small.jpg" "404 /assets/nope.php" "200 /v4/assets/app.css" "200 /v4/index.php" \
         "404 /v4/pages/chapter.php" "404 /v4/inc/routes.php" "405POST /chapter/JHN/3"; do
  want=${t%% *}; path=${t#* }
  [ -n "${NO_V4:-}" ] && [[ $path == /v4/* ]] && continue   # NO_V4=1：正式主機版（vm05 模擬）不開 /v4/ 預覽
  if [ "$want" = 405POST ]; then want=405; c=$(curl -s -o /dev/null -w '%{http_code}' -X POST --data x=1 "$BASE$path"); loc=""
  else IFS=$'\t' read -r c loc < <(req GET "$BASE$path"); fi
  if [[ $want == 301\>* ]]; then [ "$c" = 301 ] && [ "$loc" = "${want#301>}" ] && ok=1 || ok=0
  else [ "$c" = "$want" ] && ok=1 || ok=0; fi
  [ $ok = 1 ] && { r=PASS; pass=$((pass+1)); } || { r=FAIL; fail=$((fail+1)); }
  printf '%s FIX  %-40s → %s %s（預期 %s）\n' "$r" "$path" "$c" "$loc" "$want"
done

# /v4/ 預覽頁行為不變：資源仍是相對路徑 assets/、永遠 noindex、沒有 GA4、沒有 canonical
if [ -z "${NO_V4:-}" ]; then
curl -s "$BASE/v4/index.php" -o "$TMPB"
if grep -q 'href="assets/app.css' "$TMPB" && grep -q 'noindex' "$TMPB" && ! grep -q 'gtag(\|rel="canonical"\|href="/assets/' "$TMPB"; then r=PASS; pass=$((pass+1)); else r=FAIL; fail=$((fail+1)); fi
echo "$r FIX  /v4/index.php 預覽頁維持原行為（相對 assets/、noindex、無 GA4、無 canonical）"
fi

echo; echo "合計 $((pass+fail)) 項：通過 $pass、失敗 $fail"
[ $fail = 0 ]
