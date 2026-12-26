<?php
// 66 卷書代碼與章數（與 jackpu_main.cniv_book 相同，2026-12-26 自 bruno-lab 測試站 DB 取出）
// 舊網址換算與新網址驗證都用這份，不必連資料庫；卷號＝陣列順序（1 起算）。
declare(strict_types=1);

const TB_BOOK_CHAPTERS = [
    'GEN' => 50, 'EXO' => 40, 'LEV' => 27, 'NUM' => 36, 'DEU' => 34, 'JOS' => 24, 'JUG' => 21, 'RUT' => 4,
    '1SA' => 31, '2SA' => 24, '1KI' => 22, '2KI' => 25, '1CH' => 29, '2CH' => 36, 'EZR' => 10, 'NEH' => 13,
    'EST' => 10, 'JOB' => 42, 'PSM' => 150, 'PRO' => 31, 'ECC' => 12, 'SON' => 8, 'ISA' => 66, 'JER' => 52,
    'LAM' => 5, 'EZE' => 48, 'DAN' => 12, 'HOS' => 14, 'JOE' => 3, 'AMO' => 9, 'OBA' => 1, 'JON' => 4,
    'MIC' => 7, 'NAH' => 3, 'HAB' => 3, 'ZEP' => 3, 'HAG' => 2, 'ZEC' => 14, 'MAL' => 4, 'MAT' => 28,
    'MAK' => 16, 'LUK' => 24, 'JHN' => 21, 'ACT' => 28, 'ROM' => 16, '1CO' => 16, '2CO' => 13, 'GAL' => 6,
    'EPH' => 6, 'PHL' => 4, 'COL' => 4, '1TS' => 5, '2TS' => 3, '1TI' => 6, '2TI' => 4, 'TIT' => 3,
    'MON' => 1, 'HEB' => 13, 'JAS' => 5, '1PE' => 5, '2PE' => 3, '1JN' => 5, '2JN' => 1, '3JN' => 1,
    'JUD' => 1, 'REV' => 22,
];

/** 卷號（1～66）→ 代碼；不合法回 null */
function tb_book_code_by_no(int $no): ?string {
    $codes = array_keys(TB_BOOK_CHAPTERS);
    return ($no >= 1 && $no <= 66) ? $codes[$no - 1] : null;
}

/** 代碼存在且章數在範圍內 */
function tb_book_chapter_ok(string $code, int $chapter): bool {
    return isset(TB_BOOK_CHAPTERS[$code]) && $chapter >= 1 && $chapter <= TB_BOOK_CHAPTERS[$code];
}
