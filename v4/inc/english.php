<?php
// 英文經文來源（可替換）：頁面只呼叫 tb_en_verses()，不直接碰任何英文表或 API。
//
// 第一版只有本機公版（public domain）譯本，資料表與舊站 englishVerse.jsp 相同：
//   KJV、ERV → englishbible（Book 1～66）  ASV → asv  YLT → ylt  BBE → bbe（engs 英文簡稱）  WEB → web（engs）
// 不放：NIV（cniv.NIV，Biblica 授權）、NKJV（englishbible.NKJ，Thomas Nelson 授權）——舊站有授權聲明，v4 沒確認可沿用前不放。
//
// ESV（熊哥 12/26 v4esv:now：第一波英文單節就接）：另一條工作線在查授權與接法（docs/v4_esv.md）。
// 接法：在 TB_EN_SOURCES 把 ESV 的 enabled 改 true，並在 tb_en_fetch_provider() 的 'esv' 分支呼叫那邊寫的函式
//      （回傳 [節號 => 文字]，取不到回 []）；頁面、版面、轉址都不必動。版權聲明放 notice，頁面會自動顯示在該譯本下方。
declare(strict_types=1);

/**
 * 英文譯本清單（顯示順序＝陣列順序）。
 *   provider：local＝本機資料表；esv＝ESV API（尚未接）
 *   notice：版權／授權聲明，非 null 時頁面要顯示
 */
const TB_EN_SOURCES = [
    'ESV' => ['name' => 'English Standard Version', 'provider' => 'esv',   'enabled' => false,
              'notice' => 'Scripture quotations are from the ESV® Bible (The Holy Bible, English Standard Version®), © 2001 by Crossway, a publishing ministry of Good News Publishers. Used by permission. All rights reserved.'],
    'KJV' => ['name' => 'King James Version',       'provider' => 'local', 'enabled' => true, 'notice' => null],
    'WEB' => ['name' => 'World English Bible',      'provider' => 'local', 'enabled' => true, 'notice' => null],
    'ASV' => ['name' => 'American Standard Version','provider' => 'local', 'enabled' => true, 'notice' => null],
    'ERV' => ['name' => 'English Revised Version',  'provider' => 'local', 'enabled' => true, 'notice' => null],
    'BBE' => ['name' => 'Bible in Basic English',   'provider' => 'local', 'enabled' => true, 'notice' => null],
    'YLT' => ['name' => "Young's Literal Translation", 'provider' => 'local', 'enabled' => true, 'notice' => null],
];

/** bbe／web 兩張表用的英文簡稱（與舊站 CNIVBOOKNAME.jsp getBookEngs 相同，12/26 自 bruno-lab bbe 表依卷序取出） */
const TB_EN_ENGS = [
    'Gen', 'Ex', 'Lev', 'Num', 'Deut', 'Josh', 'Judg', 'Ruth', '1 Sam', '2 Sam', '1 Kin', '2 Kin', '1 Chr', '2 Chr',
    'Ezra', 'Neh', 'Esth', 'Job', 'Ps', 'Prov', 'Eccl', 'Song', 'Is', 'Jer', 'Lam', 'Ezek', 'Dan', 'Hos', 'Joel',
    'Amos', 'Obad', 'Jon', 'Mic', 'Nah', 'Hab', 'Zeph', 'Hag', 'Zech', 'Mal', 'Matt', 'Mark', 'Luke', 'John', 'Acts',
    'Rom', '1 Cor', '2 Cor', 'Gal', 'Eph', 'Phil', 'Col', '1 Thess', '2 Thess', '1 Tim', '2 Tim', 'Titus', 'Philem',
    'Heb', 'James', '1 Pet', '2 Pet', '1 John', '2 John', '3 John', 'Jude', 'Rev',
];

/** 代碼 → 卷號 1～66 */
function tb_en_book_no(string $code): ?int {
    $i = array_search($code, array_keys(TB_BOOK_CHAPTERS), true);
    return $i === false ? null : $i + 1;
}

/** 本機公版：一節。回 [譯本代碼 => 文字]，沒有的譯本不放 */
function tb_en_fetch_local(array $codes, string $book, int $ch, int $v): array {
    $no = tb_en_book_no($book);
    if ($no === null) { return []; }
    $db = tb_db();
    $out = [];
    // 表名、欄位名全部寫死；使用者輸入只走參數。這幾張表沒有 Book/Chapter/Verse 索引（與舊站相同），每次約 3 萬列掃描
    if (array_intersect($codes, ['KJV', 'ERV'])) {
        $st = $db->prepare('SELECT KJV, ERV FROM englishbible WHERE Book = ? AND Chapter = ? AND Verse = ? LIMIT 1');
        $st->execute([$no, $ch, $v]);
        if ($r = $st->fetch()) { $out['KJV'] = $r['KJV']; $out['ERV'] = $r['ERV']; }
    }
    if (in_array('ASV', $codes, true)) {
        $st = $db->prepare('SELECT ASV AS T FROM asv WHERE Book = ? AND Chapter = ? AND Verse = ? LIMIT 1');
        $st->execute([$no, $ch, $v]);
        if (($t = $st->fetchColumn()) !== false) { $out['ASV'] = $t; }
    }
    if (in_array('YLT', $codes, true)) {
        $st = $db->prepare('SELECT YLT AS T FROM ylt WHERE Book = ? AND Chapter = ? AND Verse = ? LIMIT 1');
        $st->execute([$no, $ch, $v]);
        if (($t = $st->fetchColumn()) !== false) { $out['YLT'] = $t; }
    }
    $engs = TB_EN_ENGS[$no - 1];
    if (in_array('BBE', $codes, true)) {
        $st = $db->prepare('SELECT txt FROM bbe WHERE engs = ? AND chap = ? AND sec = ? LIMIT 1');   // engs 欄有補空白，PAD SPACE 比對相等
        $st->execute([$engs, $ch, $v]);
        if (($t = $st->fetchColumn()) !== false) { $out['BBE'] = $t; }
    }
    if (in_array('WEB', $codes, true)) {
        $st = $db->prepare('SELECT txt FROM web WHERE engs = ? AND chap = ? AND sec = ? LIMIT 1');
        $st->execute([$engs, $ch, $v]);
        if (($t = $st->fetchColumn()) !== false) { $out['WEB'] = $t; }
    }
    return array_intersect_key($out, array_flip($codes));
}

/** 依 provider 分派。新的來源（ESV 等）接在這裡 */
function tb_en_fetch_provider(string $provider, array $codes, string $book, int $ch, int $v): array {
    switch ($provider) {
        case 'local':
            return tb_en_fetch_local($codes, $book, $ch, $v);
        case 'esv':
            return [];   // 尚未接（docs/v4_esv.md）；enabled=false 時不會走到這裡
    }
    return [];
}

/**
 * 一節的英文經文。回 list：[['code','name','text','notice'], ...]，依 TB_EN_SOURCES 順序、只含有文字的譯本。
 * 任何一個來源出錯只記 log、跳過那個來源，不讓整頁壞掉。
 */
function tb_en_verses(string $book, int $ch, int $v, ?array $only = null): array {
    $byProvider = [];
    foreach (TB_EN_SOURCES as $code => $src) {
        if (!$src['enabled'] || ($only !== null && !in_array($code, $only, true))) { continue; }
        $byProvider[$src['provider']][] = $code;
    }
    $texts = [];
    foreach ($byProvider as $provider => $codes) {
        try {
            $texts += tb_en_fetch_provider($provider, $codes, $book, $ch, $v);
        } catch (Throwable $e) {
            error_log('tbv4 english ' . $provider . ': ' . get_class($e) . ' ' . $e->getMessage());
        }
    }
    $out = [];
    foreach (TB_EN_SOURCES as $code => $src) {
        $t = isset($texts[$code]) ? tb_en_clean((string)$texts[$code]) : '';
        if ($t === '') { continue; }
        $out[] = ['code' => $code, 'name' => $src['name'], 'text' => $t, 'notice' => $src['notice']];
    }
    return $out;
}

/** 舊表文字有 HTML 殘留與多餘空白：去標籤、合併空白（輸出時另外 h() 轉義） */
function tb_en_clean(string $s): string {
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $s));
}
