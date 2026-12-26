<?php
// v4 新目錄網址：唯一定義處。頁面連結、legacy.php 轉址目標、nginx 前綴都以這裡為準。
// 熊哥 2026-12-26 v4url:jia：新目錄、網址不出現 v4。目錄名照執行計畫（docs/v4_rollout_plan.md 第六節 1），A 波上線前可改，
// 改名要同時改：本檔 TB_ROUTE_PREFIXES 與 tb_url_*、docs/redirects.tsv 的 target、deploy/nginx 的前綴 location。
declare(strict_types=1);
require_once __DIR__ . '/books.php';

const TB_ROUTE_PREFIXES = ['chapter', 'verse', 'daily'];

/** 中文譯本（v4 有的）；欄位名只能從這份白名單取。與 db.php 的 TB_VERSIONS 相同，這裡不連 DB 也能用 */
const TB_ROUTE_VERSIONS = ['UNV', 'NCV', 'LU', 'CNLT', 'CCB'];

function tb_url_chapter(string $book, int $chapter, ?string $version = null, ?int $verse = null): string {
    $u = '/chapter/' . $book . '/' . $chapter;
    if ($version !== null && $version !== 'UNV') { $u .= '?v=' . rawurlencode($version); }
    if ($verse !== null) { $u .= '#v' . $verse; }
    return $u;
}

function tb_url_verse(string $book, int $chapter, int $verse): string {
    return '/verse/' . $book . '/' . $chapter . '/' . $verse;
}

/** $ymd＝'YYYY-MM-DD'；null＝今天（/daily/） */
function tb_url_daily(?string $ymd = null): string {
    return '/daily/' . ($ymd ?? '');
}

/** 'YYYY-MM-DD' 是否為合法日期 */
function tb_route_date_ok(string $ymd): bool {
    if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $ymd, $m)) { return false; }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * 解析新目錄路徑。回傳頁面與參數；不是新目錄或參數不合法回 null（＝404）。
 * 只認正規形式：大寫卷代碼、沒有前導 0、沒有多餘斜線（舊網址的各種寫法由 legacy.php 一次轉成這個形式）。
 */
function tb_route_parse(string $path): ?array {
    if (preg_match('#^/chapter/([0-9A-Z]{3})/([1-9][0-9]{0,2})$#D', $path, $m)) {
        return tb_book_chapter_ok($m[1], (int)$m[2]) ? ['page' => 'chapter', 'book' => $m[1], 'chapter' => (int)$m[2]] : null;
    }
    if (preg_match('#^/verse/([0-9A-Z]{3})/([1-9][0-9]{0,2})/([1-9][0-9]{0,2})$#D', $path, $m)) {
        // 經節是否存在要查 DB，由頁面判斷（不存在回 404）
        return tb_book_chapter_ok($m[1], (int)$m[2]) ? ['page' => 'verse', 'book' => $m[1], 'chapter' => (int)$m[2], 'verse' => (int)$m[3]] : null;
    }
    if ($path === '/daily/') {
        return ['page' => 'daily', 'date' => null];
    }
    if (preg_match('#^/daily/([0-9]{4}-[0-9]{2}-[0-9]{2})$#D', $path, $m)) {
        return tb_route_date_ok($m[1]) ? ['page' => 'daily', 'date' => $m[1]] : null;
    }
    return null;
}
