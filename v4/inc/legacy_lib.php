<?php
// 舊網址 → v4 新目錄的判斷（純函式，不碰 $_SERVER、不直接連 DB；DB 查詢由呼叫端以 $lookup 注入，測試用假資料）
// 原則（docs/v4_rollout_plan.md 第三節 3）：
//   只有 GET／HEAD、沒有送出資料、參數全部認得且對得上，才 301 一次到位；其餘一律交回舊站（'old'），讓舊站照原本方式回應。
declare(strict_types=1);
require_once __DIR__ . '/routes.php';

/** 追蹤參數：出現時丟掉、不影響轉址（分享連結常帶） */
const TB_LEGACY_IGNORE_PARAM = '/^(utm_[a-z_]+|fbclid|gclid|gbraid|wbraid|_ga|_gl)$/D';

/** 舊站 Version 參數裡 v4 有的譯本（舊站白名單 UNV,CCB,NCV,CNLT,CNET,CCV,JM,NIV 與 v4 的交集） */
const TB_LEGACY_VERSION_MAP = ['UNV' => 'UNV', 'NCV' => 'NCV', 'CNLT' => 'CNLT', 'CCB' => 'CCB'];

/** resolver 名單；gen_redirects.php 用它驗 redirects.tsv */
const TB_LEGACY_RESOLVERS = ['chapter', 'verse_bcv', 'verse_bcv_num', 'verse_id', 'verse_id_daily', 'daily_date', 'daily_today'];

/** 合併重複斜線（//web/x、/web//bible/x 與舊站同頁） */
function tb_legacy_normalize_path(string $path): string {
    return preg_replace('#/{2,}#', '/', $path);
}

/**
 * 解析原始查詢字串。同名參數出現兩次回 null（舊站 Java 取第一個、PHP 取最後一個，兩邊會不一致，交回舊站）。
 * 追蹤參數直接丟掉。
 */
function tb_legacy_parse_query(string $qs): ?array {
    $out = [];
    if ($qs === '') { return $out; }
    foreach (explode('&', $qs) as $part) {
        if ($part === '') { continue; }
        $kv = explode('=', $part, 2);
        $k = urldecode($kv[0]);
        $v = isset($kv[1]) ? urldecode($kv[1]) : '';
        if ($k === '') { return null; }
        if (preg_match(TB_LEGACY_IGNORE_PARAM, $k)) { continue; }
        if (array_key_exists($k, $out)) { return null; }
        $out[$k] = $v;
    }
    return $out;
}

/** 1～3 位數字、不是 0，回整數；否則 null（舊站各頁都限 3 位以內） */
function tb_legacy_int3(string $s): ?int {
    if (!preg_match('/^[0-9]{1,3}$/D', $s)) { return null; }
    $n = (int)$s;
    return $n >= 1 ? $n : null;
}

/**
 * 各 resolver：收參數陣列，回 ['vars'=>[...], 'query'=>[...], 'fragment'=>?string]；對不上回 null。
 * $lookup：['verse_by_id' => fn(int): ?array{book,chapter,verse}, 'verse_exists' => fn(string,int,int): bool]
 */
function tb_legacy_resolve(string $name, array $p, array $lookup): ?array {
    switch ($name) {
        case 'chapter':
            // 舊站：Book 是 1～2 位卷號或三碼代碼（web 版不轉大寫，小寫在舊站是 404 → 留舊站）
            $book = $p['Book'];
            if (preg_match('/^[0-9]{1,2}$/D', $book)) { $book = tb_book_code_by_no((int)$book); }
            elseif (!preg_match('/^[0-9A-Z]{3}$/D', $book)) { $book = null; }
            $ch = tb_legacy_int3($p['Chapter']);
            if ($book === null || $ch === null || !tb_book_chapter_ok($book, $ch)) { return null; }
            $query = [];
            if (isset($p['Version'])) {
                if (!isset(TB_LEGACY_VERSION_MAP[$p['Version']])) { return null; }
                if (TB_LEGACY_VERSION_MAP[$p['Version']] !== 'UNV') { $query['v'] = TB_LEGACY_VERSION_MAP[$p['Version']]; }
            }
            $frag = null;
            if (isset($p['Verse'])) {
                $vs = tb_legacy_int3($p['Verse']);
                if ($vs === null || !($lookup['verse_exists'])($book, $ch, $vs)) { return null; }
                $frag = 'v' . $vs;
            }
            return ['vars' => ['book' => $book, 'chapter' => $ch], 'query' => $query, 'fragment' => $frag];

        case 'verse_bcv':      // chineseVerse：Book 三碼（舊站 SQL 比對不分大小寫）
        case 'verse_bcv_num':  // bibleVerseTool：Book 是卷號
            if ($name === 'verse_bcv') {
                $book = preg_match('/^[0-9A-Za-z]{3}$/D', $p['Book']) ? strtoupper($p['Book']) : null;
            } else {
                $book = preg_match('/^[0-9]{1,2}$/D', $p['Book']) ? tb_book_code_by_no((int)$p['Book']) : null;
            }
            $ch = tb_legacy_int3($p['Chapter']);
            $vs = tb_legacy_int3($p['Verse']);
            if ($book === null || $ch === null || $vs === null || !tb_book_chapter_ok($book, $ch)) { return null; }
            if (!($lookup['verse_exists'])($book, $ch, $vs)) { return null; }
            return ['vars' => ['book' => $book, 'chapter' => $ch, 'verse' => $vs], 'query' => [], 'fragment' => null];

        case 'verse_id':
        case 'verse_id_daily':
            if (!preg_match('/^[0-9]{1,7}$/D', $p['ID'])) { return null; }
            $id = (int)$p['ID'];
            if ($id < ($name === 'verse_id_daily' ? 2 : 1)) { return null; }
            if ($name === 'verse_id_daily' && isset($p['date']) && !preg_match('/^[0-9]{8}$/D', $p['date'])) { return null; }
            $r = ($lookup['verse_by_id'])($id);
            if ($r === null) { return null; }
            return ['vars' => ['book' => $r['book'], 'chapter' => (int)$r['chapter'], 'verse' => (int)$r['verse']], 'query' => [], 'fragment' => null];

        case 'daily_date':
            if (!preg_match('/^([0-9]{4})([0-9]{2})([0-9]{2})$/D', $p['date'], $m)) { return null; }
            $ymd = $m[1] . '-' . $m[2] . '-' . $m[3];
            return tb_route_date_ok($ymd) ? ['vars' => ['date' => $ymd], 'query' => [], 'fragment' => null] : null;

        case 'daily_today':
            return ['vars' => [], 'query' => [], 'fragment' => null];
    }
    throw new InvalidArgumentException('unknown resolver: ' . $name);
}

/** 樣板代入，並附查詢字串與錨點 */
function tb_legacy_build(string $target, array $res): string {
    $url = preg_replace_callback('/\{([a-z]+)\}/', function ($m) use ($res) {
        if (!array_key_exists($m[1], $res['vars'])) { throw new InvalidArgumentException('template var missing: ' . $m[1]); }
        return rawurlencode((string)$res['vars'][$m[1]]);
    }, $target);
    if ($res['query']) { $url .= '?' . http_build_query($res['query'], '', '&', PHP_QUERY_RFC3986); }
    if ($res['fragment'] !== null) { $url .= '#' . $res['fragment']; }
    return $url;
}

/**
 * 主判斷。回 ['action'=>'redirect','location'=>…,'rule'=>…] 或 ['action'=>'old','reason'=>…]。
 * $rules＝v4/inc/redirects_table.php 的內容（只含 status=on）。
 */
function tb_legacy_decide(string $method, string $requestUri, int $contentLength, array $rules, array $lookup): array {
    $method = strtoupper($method);
    if ($method !== 'GET' && $method !== 'HEAD') { return ['action' => 'old', 'reason' => 'method']; }
    if ($contentLength > 0) { return ['action' => 'old', 'reason' => 'body']; }

    $q = strpos($requestUri, '?');
    $rawPath = $q === false ? $requestUri : substr($requestUri, 0, $q);
    $qs = $q === false ? '' : substr($requestUri, $q + 1);
    $h = strpos($qs, '#');
    if ($h !== false) { $qs = substr($qs, 0, $h); }
    $path = tb_legacy_normalize_path(rawurldecode($rawPath));

    $cands = array_values(array_filter($rules, fn($r) => in_array($path, $r['paths'], true)));
    if (!$cands) { return ['action' => 'old', 'reason' => 'no-rule']; }

    $params = tb_legacy_parse_query($qs);
    if ($params === null) { return ['action' => 'old', 'reason' => 'bad-query']; }

    foreach ($cands as $r) {
        $ok = true;
        foreach ($r['require'] as $k => $val) {
            if (!isset($params[$k]) || $params[$k] === '' || ($val !== null && $params[$k] !== $val)) { $ok = false; break; }
        }
        if (!$ok) { continue; }
        $known = array_merge(array_keys($r['require']), $r['allow']);
        if (array_diff(array_keys($params), $known)) { continue; }
        foreach ($r['allow'] as $k) {
            if (isset($params[$k]) && $params[$k] === '') { return ['action' => 'old', 'reason' => 'empty-param:' . $k]; }
        }
        $res = tb_legacy_resolve($r['resolver'], $params, $lookup);
        if ($res === null) { return ['action' => 'old', 'reason' => 'no-match:' . $r['id']]; }
        return ['action' => 'redirect', 'location' => tb_legacy_build($r['target'], $res), 'rule' => $r['id']];
    }
    return ['action' => 'old', 'reason' => 'params'];
}
