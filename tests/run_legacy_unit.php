<?php
// 單元測試：舊網址判斷（不連 DB、不需要 nginx）。php tests/run_legacy_unit.php ；全過 exit 0。
// 1) tests/legacy_cases.tsv 每一列跑 tb_legacy_decide
// 2) 每個 301 目標都要能被 tb_route_parse 解析（轉過去不會落地 404 的必要條件）
// 3) 產物與 redirects.tsv 一致（gen_redirects.php --check）
declare(strict_types=1);
$root = dirname(__DIR__);
require $root . '/v4/inc/legacy_lib.php';

$fixture = [26137 => ['JHN', 3, 16], 26157 => ['JHN', 3, 36], 1 => ['GEN', 1, 1], 14237 => ['PSM', 23, 1], 31103 => ['REV', 22, 21]];
$lookup = [
    'verse_by_id' => fn(int $id) => isset($fixture[$id]) ? ['book' => $fixture[$id][0], 'chapter' => $fixture[$id][1], 'verse' => $fixture[$id][2]] : null,
    'verse_exists' => fn(string $b, int $c, int $v) => in_array([$b, $c, $v], array_values($fixture), true),
];
$rules = require $root . '/v4/inc/redirects_table.php';

$pass = 0; $fail = 0; $n = 0;
foreach (file($root . '/tests/legacy_cases.tsv', FILE_IGNORE_NEW_LINES) as $line) {
    if ($line === '' || $line[0] === '#' || str_starts_with($line, "method\t")) { continue; }
    [$method, $uri, $expect, $note] = array_pad(explode("\t", $line), 4, '');
    $n++;
    $d = tb_legacy_decide($method, $uri, $method === 'POST' ? 3 : 0, $rules, $lookup);
    $got = $d['action'] === 'redirect' ? '301 ' . $d['location'] : 'old';
    $ok = $got === $expect;
    if ($ok && $d['action'] === 'redirect') {
        $p = (string)parse_url('http://x' . $d['location'], PHP_URL_PATH);
        if (tb_route_parse($p) === null) { $ok = false; $got .= '（目標解析不了）'; }
    }
    $ok ? $pass++ : $fail++;
    printf("%s %-4s %-75s → %s%s\n", $ok ? 'PASS' : 'FAIL', $method, $uri, $got, $ok ? '' : "（預期 {$expect}）");
}

// 路由的反向檢查：正規網址可解析、非正規的回 null
$routeCases = [
    ['/chapter/JHN/3', true], ['/chapter/JHN/21', true], ['/chapter/JHN/22', false], ['/chapter/jhn/3', false],
    ['/chapter/JHN/03', false], ['/verse/JHN/3/16', true], ['/verse/XXX/1/1', false], ['/daily/', true],
    ['/daily/2026-12-26', true], ['/daily/2025-02-29', false], ['/daily', false], ['/v4/read.php', false],
];
foreach ($routeCases as [$p, $want]) {
    $n++;
    $ok = (tb_route_parse($p) !== null) === $want;
    $ok ? $pass++ : $fail++;
    printf("%s ROUTE %-30s → %s\n", $ok ? 'PASS' : 'FAIL', $p, $want ? '可解析' : '404');
}

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/gen_redirects.php') . ' --check', $rc);
$n++; $rc === 0 ? $pass++ : $fail++;

echo "\n合計 {$n} 項：通過 {$pass}、失敗 {$fail}\n";
exit($fail ? 1 : 0);
