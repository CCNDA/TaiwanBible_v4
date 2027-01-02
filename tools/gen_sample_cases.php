<?php
// 由測試站資料庫抽樣產生擴充測試（每種頁 200 筆＋邊界），輸出與 tests/legacy_cases.tsv 同格式，給 tests/http_legacy.sh 跑。
// 預期結果「獨立」從資料庫算（不呼叫 legacy_lib／routes 的判斷函式），避免拿受測程式自己產生答案。
// 用法（bruno-lab，用 php-fpm 同一個 DB 帳號）：sudo -u www-data php tools/gen_sample_cases.php > tests/sample_cases.tsv
// 固定亂數種子，重跑結果相同；資料庫內容變了才會變。
// 為什麼不用 sitemap：舊站 sitemap1~9.txt 只在正式站、A 波頁只有 readChapter 595 筆；測試站沒有這份檔，所以改從同結構的資料庫抽。
declare(strict_types=1);
$root = dirname(__DIR__);
require $root . '/v4/inc/books.php';

$N = (int)($argv[1] ?? 200);
mt_srand(20261226);

$pdo = new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=jackpu_main;charset=utf8mb4', 'www-data', null,
               [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM]);
$pdo->exec('SET SESSION max_statement_time=20');

$codes = array_keys(TB_BOOK_CHAPTERS);
$noOf = array_flip($codes);                                  // code → 0 起算
$verses = $pdo->query('SELECT ID, Book, Chapter, Verse FROM chinesebible ORDER BY ID')->fetchAll();
$exists = []; $lastVerse = [];
foreach ($verses as [$id, $b, $c, $v]) {
    $exists["$b/$c/$v"] = true;
    $lastVerse["$b/$c"] = max($lastVerse["$b/$c"] ?? 0, (int)$v);
}
// 英文對照頁：本機任何一個公版譯本有這一節就是 200（以 englishbible 的 KJV 為準，其他表同樣 31102 列）
$enHas = [];
foreach ($pdo->query("SELECT Book, Chapter, Verse FROM englishbible WHERE KJV IS NOT NULL AND KJV <> ''") as [$bn, $c, $v]) {
    if ($bn >= 1 && $bn <= 66) { $enHas[$codes[$bn - 1] . "/$c/$v"] = true; }
}
$dailyDates = [];
foreach ($pdo->query("SELECT Date FROM dailyverse d JOIN chinesebible c ON c.ID = d.BibleID") as [$d]) { $dailyDates[$d] = true; }

$out = [];
$emit = function (string $uri, string $expect, string $note) use (&$out) { $out[] = "GET\t$uri\t$expect\t$note"; };
$pick = fn(array $a) => $a[mt_rand(0, count($a) - 1)];
$randVerse = fn() => $verses[mt_rand(0, count($verses) - 1)];
$randDate = function () {
    $y = mt_rand(2000, 2099); $m = mt_rand(1, 12);
    $d = mt_rand(1, cal_days_in_month(CAL_GREGORIAN, $m, $y));
    return [$y, $m, $d];
};

// 1. 聖經閱讀 readChapter（/web/、/m/、/bible/；卷號或代碼；Version）
$verMap = ['' => '', 'UNV' => '', 'NCV' => '?v=NCV', 'CNLT' => '?v=CNLT', 'CCB' => '?v=CCB'];
for ($i = 0; $i < $N; $i++) {
    $code = $pick($codes); $ch = mt_rand(1, TB_BOOK_CHAPTERS[$code]);
    $path = $pick(['/web/bible/readChapter.jsp', '/m/bible/readChapter.jsp', '/bible/readChapter.jsp', '/web//bible/readChapter.jsp']);
    $book = mt_rand(0, 1) ? (string)($noOf[$code] + 1) : $code;
    $ver = $pick(array_keys($verMap));
    $q = "Book=$book&Chapter=$ch" . ($ver !== '' ? "&Version=$ver" : '');
    $emit("$path?$q", "301 /chapter/$code/$ch" . $verMap[$ver], 'sample readChapter');
}
// 1b. 邊界：超出章數、NIV 等 v4 沒有的譯本 → 留舊站
for ($i = 0; $i < 50; $i++) {
    $code = $pick($codes);
    $emit('/web/bible/readChapter.jsp?Book=' . ($noOf[$code] + 1) . '&Chapter=' . (TB_BOOK_CHAPTERS[$code] + 1), 'old', 'edge 超出章數');
}
for ($i = 0; $i < 20; $i++) {
    $code = $pick($codes);
    $emit("/m/bible/readChapter.jsp?Book=$code&Chapter=1&Version=" . $pick(['NIV', 'CNET', 'CCV', 'JM']), 'old', 'edge v4 沒有的譯本');
}

// 2. 單節 chineseVerse：Book/Chapter/Verse 與 ID
for ($i = 0; $i < $N; $i++) {
    [$id, $b, $c, $v] = $randVerse();
    $bb = mt_rand(0, 3) ? $b : strtolower($b);              // 舊站 SQL 不分大小寫
    $emit("/web/bibleenglish/chineseVerse.jsp?Book=$bb&Chapter=$c&Verse=$v", "301 /verse/$b/$c/$v", 'sample chineseVerse BCV');
}
for ($i = 0; $i < $N; $i++) {
    [$id, $b, $c, $v] = $randVerse();
    $emit("/web/bibleenglish/chineseVerse.jsp?ID=$id", "301 /verse/$b/$c/$v", 'sample chineseVerse ID');
}
for ($i = 0; $i < 30; $i++) {
    $code = $pick($codes); $ch = mt_rand(1, TB_BOOK_CHAPTERS[$code]);
    $emit("/web/bibleenglish/chineseVerse.jsp?Book=$code&Chapter=$ch&Verse=" . ($lastVerse["$code/$ch"] + 1), 'old', 'edge 經節不存在');
}

// 3. 手機版選經文 bibleVerseTool：r2 起 verse-tool 是 hold（正式站 SQL 注入止血中，整頁留舊站），不產生抽樣。
//    不要改成預期 old 照打：bruno-lab 舊站這頁 action=submit 每次請求漏一條 DB 連線，200 筆×2 次會把 lab MariaDB（151）吃滿。
//    止血拆除、改回 on 時恢復：$emit('/m/bible/bibleVerseTool.jsp?action=submit&Book=' . ($noOf[$b] + 1) . "&Chapter=$c&Verse=$v", "301 /verse/$b/$c/$v", 'sample bibleVerseTool');

// 4. 每日經文 dailyverse：ID（>1）、date
for ($i = 0; $i < $N; $i++) {
    do { [$id, $b, $c, $v] = $randVerse(); } while ((int)$id < 2);
    $path = $pick(['/web/bible/dailyverse.jsp', '/m/bible/dailyverse.jsp']);
    $emit("$path?ID=$id", "301 /verse/$b/$c/$v", 'sample dailyverse ID');
}
for ($i = 0; $i < $N; $i++) {
    [$y, $m, $d] = $randDate();
    $path = $pick(['/web/bible/dailyverse.jsp', '/m/bible/dailyverse.jsp']);
    $ymd = sprintf('%04d-%02d-%02d', $y, $m, $d);
    $emit(sprintf('%s?date=%04d%02d%02d', $path, $y, $m, $d), "301 /daily/$ymd", 'sample dailyverse date');
}

// 5. 新目錄頁本身
for ($i = 0; $i < $N; $i++) {
    $code = $pick($codes); $ch = mt_rand(1, TB_BOOK_CHAPTERS[$code]);
    $v = $pick(['', '', '?v=NCV', '?v=LU', '?v=CNLT', '?v=CCB']);
    $emit("/chapter/$code/$ch$v", '200', 'page chapter');
}
for ($i = 0; $i < 50; $i++) {
    $code = $pick($codes);
    $emit("/chapter/$code/" . (TB_BOOK_CHAPTERS[$code] + 1), '404', 'page chapter 超出章數');
}
for ($i = 0; $i < $N; $i++) {
    [$id, $b, $c, $v] = $randVerse();
    $emit("/verse/$b/$c/$v", '200', 'page verse');
}
for ($i = 0; $i < $N; $i++) {
    [$id, $b, $c, $v] = $randVerse();
    $emit("/verse/$b/$c/$v/en", isset($enHas["$b/$c/$v"]) ? '200' : '404', 'page verse en');
}
for ($i = 0; $i < 50; $i++) {
    $code = $pick($codes); $ch = mt_rand(1, TB_BOOK_CHAPTERS[$code]);
    $emit("/verse/$code/$ch/" . ($lastVerse["$code/$ch"] + 1), '404', 'page verse 經節不存在');
}
for ($i = 0; $i < $N; $i++) {
    [$y, $m, $d] = $randDate();
    $emit(sprintf('/daily/%04d-%02d-%02d', $y, $m, $d), isset($dailyDates[sprintf('%02d%02d', $m, $d)]) ? '200' : '404', 'page daily');
}

echo "# 自動產生：tools/gen_sample_cases.php（種子 20261226，每種 $N 筆）。不要手改；資料庫變了就重產。\n";
echo "method\turi\texpect\tnote\n";
echo implode("\n", $out), "\n";
fwrite(STDERR, 'gen_sample_cases: ' . count($out) . " 列\n");
