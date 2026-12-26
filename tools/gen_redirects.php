<?php
// 由 docs/redirects.tsv 產生兩個產物（一份資料、兩個產物，避免兩邊各改各的）：
//   v4/inc/redirects_table.php                 legacy.php 查表用（只含 status=on）
//   deploy/nginx/tbv4_legacy_locations.conf    nginx：哪些舊路徑交給 legacy.php（只含 status=on）
// 用法：php tools/gen_redirects.php          產生／覆寫兩個檔
//       php tools/gen_redirects.php --check  只比對，產物與 tsv 不一致就 exit 1（測試與部署前跑）
declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/v4/inc/legacy_lib.php';

function fail(string $msg): never { fwrite(STDERR, "gen_redirects: $msg\n"); exit(2); }

$tsv = $root . '/docs/redirects.tsv';
$lines = file($tsv, FILE_IGNORE_NEW_LINES);
if ($lines === false) { fail("讀不到 $tsv"); }

$header = null; $rules = []; $ids = [];
foreach ($lines as $i => $line) {
    $ln = $i + 1;
    $line = rtrim($line, "\r");
    if ($line === '' || $line[0] === '#') { continue; }
    $cols = explode("\t", $line);
    if ($header === null) { $header = $cols; continue; }
    if (count($cols) !== count($header)) { fail("第 $ln 行欄數 " . count($cols) . "，應為 " . count($header)); }
    $row = array_combine($header, $cols);
    $id = $row['id'];
    if (!preg_match('/^[a-z0-9-]+$/D', $id) || isset($ids[$id])) { fail("第 $ln 行 id 不合法或重複：$id"); }
    $ids[$id] = true;
    if (!in_array($row['status'], ['on', 'hold'], true)) { fail("第 $ln 行 status 只能 on／hold"); }
    if (!preg_match('/^[A-C]$/D', $row['wave'])) { fail("第 $ln 行 wave 只能 A／B／C"); }
    if (!in_array($row['resolver'], TB_LEGACY_RESOLVERS, true)) { fail("第 $ln 行 resolver 不認得：{$row['resolver']}"); }
    $paths = array_values(array_filter(array_map('trim', explode(',', $row['old_paths']))));
    if (!$paths) { fail("第 $ln 行沒有 old_paths"); }
    foreach ($paths as $p) {
        if (!preg_match('#^(/[A-Za-z0-9_.-]+)+\.jsp$#D', $p) || $p !== tb_legacy_normalize_path($p)) { fail("第 $ln 行路徑不合法：$p"); }
    }
    $require = [];
    foreach (array_filter(array_map('trim', explode(',', $row['require']))) as $r) {
        [$k, $v] = array_pad(explode('=', $r, 2), 2, null);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $k)) { fail("第 $ln 行 require 參數名不合法：$k"); }
        $require[$k] = $v;
    }
    $allow = array_values(array_filter(array_map('trim', explode(',', $row['allow']))));
    if (!str_starts_with($row['target'], '/')) { fail("第 $ln 行 target 要以 / 開頭"); }
    if ($row['status'] !== 'on') { continue; }
    $rules[] = ['id' => $id, 'wave' => $row['wave'], 'paths' => $paths, 'require' => $require,
                'allow' => $allow, 'resolver' => $row['resolver'], 'target' => $row['target']];
}
if ($header === null) { fail('tsv 沒有表頭'); }

// 同一路徑跨波次一致性：舊路徑的 301 是永久的，一條 on 規則的 target 前綴必須是 routes.php 認得的新目錄
foreach ($rules as $r) {
    $prefix = explode('/', $r['target'])[1] ?? '';
    if (!in_array($prefix, TB_ROUTE_PREFIXES, true)) { fail("規則 {$r['id']} 的 target 不在 TB_ROUTE_PREFIXES：{$r['target']}"); }
}

$sha = substr(hash('sha256', implode("\n", $lines)), 0, 12);
$php = "<?php\n// 自動產生，不要手改：來源 docs/redirects.tsv（sha256 前 12 碼 {$sha}），產生器 tools/gen_redirects.php\n"
     . "declare(strict_types=1);\n\nreturn " . var_export($rules, true) . ";\n";

$paths = [];
foreach ($rules as $r) { foreach ($r['paths'] as $p) { $paths[$p][] = $r['id']; } }
ksort($paths);
$ng = "# 自動產生，不要手改：來源 docs/redirects.tsv（sha256 前 12 碼 {$sha}），產生器 tools/gen_redirects.php\n"
    . "# 放在 server 區塊內 include；snippets/tbv4_legacy_handler.conf 由各環境自備（GET/HEAD 交 legacy.php，其他直接給舊站）。\n"
    . "# 用精確比對：merge_slashes 會把 //web/x 正規化後比對；帶 ;jsessionid 的不會命中，照舊給舊站。\n";
foreach ($paths as $p => $rids) {
    $ng .= "location = $p { include snippets/tbv4_legacy_handler.conf; }   # " . implode(',', $rids) . "\n";
}

$outs = [$root . '/v4/inc/redirects_table.php' => $php, $root . '/deploy/nginx/tbv4_legacy_locations.conf' => $ng];
$check = in_array('--check', $argv, true);
$bad = 0;
foreach ($outs as $f => $content) {
    if ($check) {
        $cur = @file_get_contents($f);
        if ($cur !== $content) { fwrite(STDERR, "不一致：{$f}（請重跑 php tools/gen_redirects.php）\n"); $bad++; }
    } else {
        if (file_put_contents($f, $content) === false) { fail("寫不進 $f"); }
        echo "寫入 $f\n";
    }
}
echo ($check ? ($bad ? "check 失敗 $bad 個\n" : "check 通過：") : '') . count($rules) . " 條規則（on），" . count($paths) . " 個舊路徑\n";
exit($bad ? 1 : 0);
