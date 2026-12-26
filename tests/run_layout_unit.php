<?php
// 單元測試：正式版 layout 依環境決定 noindex／GA4／canonical（不連 DB）。php tests/run_layout_unit.php ；全過 exit 0。
declare(strict_types=1);
define('TB_FRONT', true);
$root = dirname(__DIR__);
require $root . '/v4/inc/routes.php';
require $root . '/v4/inc/layout.php';
if (!function_exists('h')) {
    function h(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    printf("%s %s\n", $ok ? 'PASS' : 'FAIL', $name);
}

$prod = ['TB_ENV' => 'prod', 'HTTP_HOST' => 'taiwanbible.com'];
$cases = [
    'prod：TB_ENV=prod＋Host 正式' => [$prod, 'prod'],
    'prod：Host 帶埠號、大寫' => [['TB_ENV' => 'prod', 'HTTP_HOST' => 'TaiwanBible.com:443'], 'prod'],
    'test：TB_ENV=prod 但 Host 是測試站' => [['TB_ENV' => 'prod', 'HTTP_HOST' => 'beta.taiwanbible.com'], 'test'],
    'test：TB_ENV=prod 但 Host 是 www（正式站已 301 到不帶 www）' => [['TB_ENV' => 'prod', 'HTTP_HOST' => 'www.taiwanbible.com'], 'test'],
    'test：Host 正式但沒有 TB_ENV（偽造 Host 打測試機）' => [['HTTP_HOST' => 'taiwanbible.com'], 'test'],
    'test：TB_ENV=test' => [['TB_ENV' => 'test', 'HTTP_HOST' => 'taiwanbible.com'], 'test'],
    'test：什麼都沒有' => [[], 'test'],
];
foreach ($cases as $name => [$srv, $want]) { check("env $name", tb_env($srv) === $want); }

$meta = ['canonical' => '/verse/JHN/3/16', 'description' => '約翰福音 3:16 "<x>'];
$hp = tb_head_meta($meta, $prod);
$ht = tb_head_meta($meta, ['TB_ENV' => 'test', 'HTTP_HOST' => '127.0.0.1:8093']);
check('prod 沒有 noindex', !str_contains($hp, 'noindex'));
check('prod 有 GA4 G-D4MDB9RZZM', substr_count($hp, 'G-D4MDB9RZZM') === 2);
check('prod canonical 指 https://taiwanbible.com/verse/JHN/3/16', str_contains($hp, '<link rel="canonical" href="https://taiwanbible.com/verse/JHN/3/16">'));
check('description 有轉義', str_contains($hp, '&quot;&lt;x&gt;') && !str_contains($hp, '"<x>'));
check('test 有 noindex', str_contains($ht, '<meta name="robots" content="noindex">'));
check('test 沒有 GA4', !str_contains($ht, 'googletagmanager') && !str_contains($ht, 'gtag('));
check('test 仍有 canonical（指正式網址）', str_contains($ht, 'https://taiwanbible.com/verse/JHN/3/16'));
$h404 = tb_head_meta(['noindex' => true], $prod);
check('prod 的 404（noindex=true）有 noindex、沒有 canonical', str_contains($h404, 'noindex') && !str_contains($h404, 'canonical'));
check('canonical 去掉 #錨點', tb_canonical_url('/chapter/JHN/3#v16') === 'https://taiwanbible.com/chapter/JHN/3');
check('chapter ?v 保留在 canonical', tb_canonical_url(tb_url_chapter('JHN', 3, 'NCV')) === 'https://taiwanbible.com/chapter/JHN/3?v=NCV');
check('新目錄資源走 /assets/', tb_asset('app.css') === '/assets/app.css');
check('新目錄選單沒有 v4 與 .php 網址', !array_filter(tb_nav_items(), fn($i) => $i[2] === null || str_contains($i[2], 'v4') || str_ends_with($i[2], '.php')));

echo "\n合計 " . ($pass + $fail) . " 項：通過 {$pass}、失敗 {$fail}\n";
exit($fail ? 1 : 0);
