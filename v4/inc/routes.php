<?php
// v4 新目錄網址：唯一定義處。頁面連結、legacy.php 轉址目標、nginx 前綴都以這裡為準。
// 熊哥 2026-12-26 v4url:jia：新目錄、網址不出現 v4。目錄名照執行計畫（docs/v4_rollout_plan.md 第六節 1），A 波上線前可改，
// 改名要同時改：本檔 TB_ROUTE_PREFIXES 與 tb_url_*、docs/redirects.tsv 的 target、deploy/nginx 的前綴 location。
declare(strict_types=1);
require_once __DIR__ . '/books.php';

const TB_ROUTE_PREFIXES = ['chapter', 'verse', 'daily'];

/** 中文譯本（v4 有的）；欄位名只能從這份白名單取。與 db.php 的 TB_VERSIONS 相同，這裡不連 DB 也能用 */
const TB_ROUTE_VERSIONS = ['UNV', 'NCV', 'LU', 'CNLT', 'CCB'];

/** 每日經文接受的年份（只看月日，年份不影響內容；限範圍避免無限多個網址被爬） */
const TB_DAILY_YEAR_MIN = 2000;
const TB_DAILY_YEAR_MAX = 2099;

function tb_url_chapter_index(): string {
    return '/chapter/';
}

function tb_url_chapter(string $book, int $chapter, ?string $version = null, ?int $verse = null): string {
    $u = '/chapter/' . $book . '/' . $chapter;
    if ($version !== null && $version !== 'UNV') { $u .= '?v=' . rawurlencode($version); }
    if ($verse !== null) { $u .= '#v' . $verse; }
    return $u;
}

function tb_url_verse(string $book, int $chapter, int $verse, bool $english = false): string {
    return '/verse/' . $book . '/' . $chapter . '/' . $verse . ($english ? '/en' : '');
}

/** $ymd＝'YYYY-MM-DD'；null＝今天（/daily/） */
function tb_url_daily(?string $ymd = null): string {
    return '/daily/' . ($ymd ?? '');
}

/** 'YYYY-MM-DD' 是否為合法日期（且在每日經文接受的年份內） */
function tb_route_date_ok(string $ymd): bool {
    if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $ymd, $m)) { return false; }
    $y = (int)$m[1];
    return $y >= TB_DAILY_YEAR_MIN && $y <= TB_DAILY_YEAR_MAX && checkdate((int)$m[2], (int)$m[3], $y);
}

/**
 * 卷的寫法 → 正規代碼。認：大寫三碼（正規）、小寫三碼、1～66 卷號（可有前導 0）。其他回 null。
 */
function tb_route_book(string $s): ?string {
    if (preg_match('/^[0-9]{1,2}$/D', $s)) { return tb_book_code_by_no((int)$s); }
    if (preg_match('/^[0-9A-Za-z]{3}$/D', $s)) {
        $u = strtoupper($s);
        return isset(TB_BOOK_CHAPTERS[$u]) ? $u : null;
    }
    return null;
}

/** 章／節數字：1～3 位、可有前導 0、不可為 0 */
function tb_route_num(string $s): ?int {
    if (!preg_match('/^[0-9]{1,3}$/D', $s)) { return null; }
    $n = (int)$s;
    return $n >= 1 ? $n : null;
}

/**
 * 解析新目錄路徑。回傳：
 *   ['page' => ..., 參數...]   正規網址，交給 pages/<page>.php
 *   ['redirect' => '/...']      同一頁的其他寫法（小寫卷名、卷號、前導 0、結尾多一個斜線）→ 301 到正規網址
 *   null                        不是新目錄或參數不合法（超出章數、卷不存在、日期不合法）→ 404
 * 經節是否存在要查 DB，由頁面判斷（不存在回 404）。
 */
function tb_route_parse(string $path): ?array {
    if ($path === '/chapter/') {
        return ['page' => 'chapter_index'];
    }
    if (preg_match('#^/chapter/([^/]+)/([^/]+)(/?)$#D', $path, $m)) {
        $b = tb_route_book($m[1]);
        $c = tb_route_num($m[2]);
        if ($b === null || $c === null || !tb_book_chapter_ok($b, $c)) { return null; }
        $canon = tb_url_chapter($b, $c);
        return $canon === $path ? ['page' => 'chapter', 'book' => $b, 'chapter' => $c] : ['redirect' => $canon];
    }
    if (preg_match('#^/verse/([^/]+)/([^/]+)/([^/]+)(/en)?(/?)$#D', $path, $m)) {
        $b = tb_route_book($m[1]);
        $c = tb_route_num($m[2]);
        $v = tb_route_num($m[3]);
        if ($b === null || $c === null || $v === null || !tb_book_chapter_ok($b, $c)) { return null; }
        $en = ($m[4] ?? '') === '/en';
        $canon = tb_url_verse($b, $c, $v, $en);
        if ($canon !== $path) { return ['redirect' => $canon]; }
        return ['page' => $en ? 'verse_en' : 'verse', 'book' => $b, 'chapter' => $c, 'verse' => $v];
    }
    if ($path === '/daily/') {
        return ['page' => 'daily', 'date' => null];
    }
    if (preg_match('#^/daily/([0-9]{4}-[0-9]{2}-[0-9]{2})(/?)$#D', $path, $m)) {
        if (!tb_route_date_ok($m[1])) { return null; }
        return $m[2] === '' ? ['page' => 'daily', 'date' => $m[1]] : ['redirect' => tb_url_daily($m[1])];
    }
    return null;
}
