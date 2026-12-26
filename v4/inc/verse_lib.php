<?php
// 單節經文（中文／英文兩頁共用）：讀一節的中文各譯本、前後節
declare(strict_types=1);
require_once __DIR__ . '/english.php';

/** 一節的中文各譯本；不存在回 null。回 ['id'=>…, 'zh'=>[代碼=>文字（已去標籤、空的不放）]] */
function tb_verse_zh(string $b, int $c, int $n): ?array {
    $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys(TB_VERSIONS)));   // 白名單欄位
    $st = tb_db()->prepare("SELECT ID, $cols FROM chinesebible WHERE Book = ? AND Chapter = ? AND Verse = ? LIMIT 1");
    $st->execute([$b, $c, $n]);
    $row = $st->fetch();
    if (!$row) { return null; }
    $zh = [];
    foreach (TB_VERSIONS as $code => $name) {
        $t = trim(strip_tags((string)($row[$code] ?? '')));
        if ($t !== '') { $zh[$code] = $t; }
    }
    return ['id' => (int)$row['ID'], 'zh' => $zh];
}

/** 這一章最後一節 */
function tb_chapter_last_verse(string $b, int $c): int {
    $st = tb_db()->prepare('SELECT MAX(Verse) FROM chinesebible WHERE Book = ? AND Chapter = ?');
    $st->execute([$b, $c]);
    return (int)$st->fetchColumn();
}

/** 前一節／後一節（跨章不跨卷）：回 ['prev'=>[b,c,v]|null, 'next'=>[b,c,v]|null] */
function tb_verse_neighbors(string $b, int $c, int $n): array {
    $last = tb_chapter_last_verse($b, $c);
    $prev = null; $next = null;
    if ($n > 1) { $prev = [$b, $c, $n - 1]; }
    elseif ($c > 1) { $prev = [$b, $c - 1, tb_chapter_last_verse($b, $c - 1)]; }
    if ($n < $last) { $next = [$b, $c, $n + 1]; }
    elseif ($c < TB_BOOK_CHAPTERS[$b]) { $next = [$b, $c + 1, 1]; }
    return ['prev' => $prev, 'next' => $next];
}

/** 摘要（meta description）：最多 80 字 */
function tb_excerpt(string $s, int $max = 80): string {
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}
