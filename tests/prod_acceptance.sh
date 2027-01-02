#!/usr/bin/env bash
# v4 A 波上線驗收（外部 curl）。清單說明見 docs/v4_wave_a_acceptance.md。小布 2026-12-26，票 1221672383170955。
#   bash tests/prod_acceptance.sh pre  [BASE] [--host H]    第一段（新目錄已開、舊網址【不】轉）
#   bash tests/prod_acceptance.sh live [BASE] [--host H]    第二段（舊網址 301）
#   bash tests/prod_acceptance.sh none [BASE] [--host H]    回滾到沒有 v4 之後
# BASE 預設 https://taiwanbible.com（走 Cloudflare，與讀者相同）。--host 用在模擬環境（http://127.0.0.1:8094 --host taiwanbible.com）。
# 對正式站只送 GET／HEAD，而且只打 v4 新路徑與 7 條規則的舊網址（都是現有常用頁）；POST 那項只在模擬環境跑。
set -u
STAGE=${1:?pre|live|none}; BASE=${2:-https://taiwanbible.com}; HOSTH=""
[ "${3:-}" = --host ] && HOSTH=${4:-}
CF=0; [ "$BASE" = https://taiwanbible.com ] && CF=1
pass=0; fail=0; T=$(mktemp); trap 'rm -f "$T"' EXIT
C=(curl -s --max-time 20 -A "tbv4-acceptance/1.0")
[ -n "$HOSTH" ] && C+=(-H "Host: $HOSTH")
r() { if [ "$1" = 1 ]; then pass=$((pass+1)); echo "PASS $2"; else fail=$((fail+1)); echo "FAIL $2 ${3:-}"; fi; }
code() { "${C[@]}" -o /dev/null -w '%{http_code}' "$BASE$1"; }
hdrs() { "${C[@]}" -o /dev/null -D - ${2:+-X $2} ${2:+--data x=1} "$BASE$1" | tr -d '\r'; }
loc() { hdrs "$1" | awk -F': ' 'tolower($1)=="location"{print $2; exit}'; }

# 舊網址代表（每條 A 波規則一個）與預期新網址
LEGACY=(
  "/web/bible/readChapter.jsp?Book=43&Chapter=3|/chapter/JHN/3"
  "/m/bible/readChapter.jsp?Book=43&Chapter=3&Version=NCV|/chapter/JHN/3?v=NCV"
  "/bible/readChapter.jsp?Book=19&Chapter=23|/chapter/PSM/23"
  "/web/bibleenglish/chineseVerse.jsp?Book=JHN&Chapter=3&Verse=16|/verse/JHN/3/16"
  "/web/bibleenglish/chineseVerse.jsp?ID=26137|/verse/JHN/3/16"
  "/web/bible/dailyverse.jsp|/daily/"
  "/m/bible/dailyverse.jsp?date=20240229|/daily/2024-02-29"
  "/web/bible/dailyverse.jsp?ID=26137|/verse/JHN/3/16"
)
# 一律留給舊站的（任何階段都不能 301 到新目錄）
KEEP=(
  "/m/bible/readChapter.jsp?Book=43&Chapter=3&Version=NIV"
  "/web/bible/readChapter.jsp?Book=43&Chapter=3&foo=1"
  "/web/bibleenglish/englishVerse.jsp?ID=26137"
  "/web/bibleenglish/dailyVerseEng.jsp?ID=26137"
  "/m/bible/bibleVerseTool.jsp?action=submit&Book=43&Chapter=3&Verse=16"   # r2：verse-tool hold（正式站 SQL 注入止血 503）
)

if [ "$STAGE" = none ]; then
  for u in /chapter/JHN/3 /verse/JHN/3/16 /daily/; do
    "${C[@]}" -o "$T" "$BASE$u"; r $( ! grep -q 'href="/assets/app.css' "$T" && echo 1 || echo 0) "回滾後 $u 不是 v4 頁"
  done
  "${C[@]}" -o "$T" "$BASE/assets/app.css"; r $( ! grep -q '新版台灣聖經網 v4' "$T" && echo 1 || echo 0) "回滾後 /assets/app.css 不是 v4 的檔"
  l=$(loc "/web/bible/readChapter.jsp?Book=43&Chapter=3"); r $([[ ! $l =~ ^/(chapter|verse|daily)/ ]] && echo 1 || echo 0) "回滾後舊網址不轉" "$l"
  echo "合計：通過 $pass、失敗 $fail"; [ $fail = 0 ]; exit
fi

# ── 1. 新路徑 200 ─────────────────────────────────────────────
for u in /chapter/ /chapter/JHN/3 "/chapter/JHN/3?v=NCV" /verse/JHN/3/16 /verse/JHN/3/16/en /daily/ /daily/2024-02-29 /assets/app.css /assets/logo_small.jpg; do
  c=$(code "$u"); r $([ "$c" = 200 ] && echo 1 || echo 0) "新路徑 $u 200" "（$c）"
done
ct=$(hdrs /assets/app.css | awk -F': ' 'tolower($1)=="content-type"{print $2}'); r $([[ $ct == text/css* ]] && echo 1 || echo 0) "/assets/app.css 是 text/css" "（$ct）"
r $([ "$(loc /chapter)" = /chapter/ ] && echo 1 || echo 0) "/chapter → 301 /chapter/"
r $([ "$(loc /chapter/jhn/3)" = /chapter/JHN/3 ] && echo 1 || echo 0) "/chapter/jhn/3 → 301 /chapter/JHN/3"
c=$(code /chapter/JHN/22); "${C[@]}" -o "$T" "$BASE/chapter/JHN/22"
r $([ "$c" = 404 ] && grep -q 'noindex' "$T" && echo 1 || echo 0) "/chapter/JHN/22 站內 404 且 noindex" "（$c）"
c=$(code /assets/front.php); r $([ "$c" = 404 ] && echo 1 || echo 0) "/assets/front.php 404（PHP 不從 /assets/ 執行）" "（$c）"

# ── 2. 正式模式：沒有 noindex、有 GA4、canonical 指正式網域、沒有 X-Powered-By ─────
"${C[@]}" -o "$T" "$BASE/chapter/JHN/3"
r $( ! grep -q 'name="robots" content="noindex"' "$T" && echo 1 || echo 0) "正式站頁面沒有 noindex"
r $(grep -q 'G-D4MDB9RZZM' "$T" && echo 1 || echo 0) "正式站頁面有 GA4 G-D4MDB9RZZM"
r $(grep -q '<link rel="canonical" href="https://taiwanbible.com/chapter/JHN/3">' "$T" && echo 1 || echo 0) "canonical＝https://taiwanbible.com/chapter/JHN/3"
H=$(hdrs /chapter/JHN/3)
r $( ! grep -qi '^x-powered-by' <<<"$H" && echo 1 || echo 0) "沒有 X-Powered-By"
r $(grep -qi '^cache-control: no-cache' <<<"$H" && echo 1 || echo 0) "頁面 Cache-Control: no-cache"
if [ $CF = 1 ]; then
  sleep 1; cs=$(hdrs /chapter/JHN/3 | awk -F': ' 'tolower($1)=="cf-cache-status"{print $2}')
  r $([ "$cs" != HIT ] && echo 1 || echo 0) "Cloudflare 沒有整頁快取（cf-cache-status=$cs）"
fi

# ── 3. 舊網址：pre＝不轉、live＝301 到預期 ──────────────────────────
for p in "${LEGACY[@]}"; do
  u=${p%%|*}; want=${p#*|}; h=$(hdrs "$u"); c=$(awk 'NR==1{print $2}' <<<"$h"); l=$(awk -F': ' 'tolower($1)=="location"{print $2; exit}' <<<"$h")
  if [ "$STAGE" = pre ]; then
    r $([[ ! $l =~ ^/(chapter|verse|daily)/ ]] && ! grep -qi '^x-tb-legacy' <<<"$h" && echo 1 || echo 0) "第一段：舊網址暫不轉 $u" "（$c $l）"
  else
    r $([ "$c" = 301 ] && [ "$l" = "$want" ] && grep -qi '^x-tb-legacy' <<<"$h" && echo 1 || echo 0) "第二段：$u → 301 $want" "（$c $l）"
    fc=$(code "${want%%#*}"); r $([ "$fc" = 200 ] && echo 1 || echo 0) "第二段：落地 $want 200" "（$fc）"
  fi
done
for u in "${KEEP[@]}"; do
  l=$(loc "$u"); r $([[ ! $l =~ ^/(chapter|verse|daily)/ ]] && echo 1 || echo 0) "留舊站：$u" "（$l）"
done
if [ $CF = 0 ]; then   # POST 只在模擬環境測：不對正式站舊 JSP 送 POST
  h=$(hdrs "/web/bible/readChapter.jsp?Book=43&Chapter=3" POST); c=$(awk 'NR==1{print $2}' <<<"$h")
  r $([ "$c" != 301 ] && echo 1 || echo 0) "POST 舊網址不轉（$c）"
fi

# ── 4. 既有頁不受影響 ─────────────────────────────────────────
for u in / /web/imgs/cross.gif /m/; do c=$(code "$u"); r $([[ $c =~ ^(200|301|302)$ ]] && echo 1 || echo 0) "既有頁 $u 正常" "（$c）"; done

echo "合計：通過 $pass、失敗 $fail"
[ $fail = 0 ]
