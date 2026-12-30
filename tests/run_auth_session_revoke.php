<?php
// v4 登入 callback「寫入成功、讀回暫時失敗」的回歸測試（大沈 12/30 三審）。
// 用 php -S 起真的 HTTP 伺服器（tests/sf_router.php＋假儲存端），所以看得到真的回應標頭：
//   ①callback 回 503、沒有 Location、Set-Cookie 撤掉 TBV4SESS（Max-Age=0）
//   ②儲存端那筆會員 session 已刪
//   ③儲存端恢復後，下一次請求帶同一個 session cookie → 訪客
// 對照：ok 模式（不注入失敗）要 303＋下一次請求是登入狀態，證明這個測試偵測得到「已登入」。
//   php tests/run_auth_session_revoke.php [--root <有 v4/ 的目錄>]   （預設＝本 repo；拿舊版目錄來跑，舊版要失敗）
// 不需要資料庫、nginx、正式金鑰；只開 127.0.0.1 的隨機埠，跑完關掉。
declare(strict_types=1);

$root = dirname(__DIR__);
for ($i = 1; $i < $argc; $i++) { if ($argv[$i] === '--root') { $root = rtrim((string)($argv[++$i] ?? ''), '/'); } }
require_once $root . '/v4/inc/auth.php';

$pass = 0; $fail = 0;
$chk = function (bool $c, string $name, string $detail = '') use (&$pass, &$fail): void {
    if ($c) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name" . ($detail !== '' ? "（{$detail}）" : '') . "\n"; }
};

/** 起 php -S，送 callback，再帶同一個 cookie 打 /__whoami */
function sfr_run(string $root, string $mode): array {
    $dir = sys_get_temp_dir() . '/tbv4sfr_' . getmypid() . '_' . $mode;
    @mkdir($dir, 0700); @mkdir("$dir/nonce", 0700);
    $key = random_bytes(32);
    file_put_contents("$dir/key", bin2hex($key) . "\n");
    $port = random_int(20000, 29999);
    $env = ['SFR_DIR' => $dir, 'SFR_ROOT' => $root, 'SFR_MODE' => $mode,
            'TBV4_TBT_KEY_FILE' => "$dir/key", 'TBV4_TBT_NONCE_DIR' => "$dir/nonce", 'PATH' => (string)getenv('PATH')];
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/sf_router.php'],
                      [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/server.log", 'a'], 2 => ['file', "$dir/server.log", 'a']],
                      $pipes, $root, $env);
    for ($t = 0; $t < 50; $t++) { $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.2); if ($s) { fclose($s); break; } usleep(100000); }

    $st = bin2hex(random_bytes(16));
    $tbt = tb_tbt_sign(['v' => 1, 'aud' => 'tbv4', 'u' => 'v4sso_t1', 'nm' => '登入測試', 's' => $st,
                        'x' => '/chapter/JHN/3', 't' => time(), 'n' => bin2hex(random_bytes(16))], $key);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: " . TB_STATE_COOKIE . "=$st-" . time() . "\r\n",
        'content' => http_build_query(['tbt' => $tbt])]]);
    $body = (string)@file_get_contents("http://127.0.0.1:$port/auth/callback", false, $ctx);
    $h1 = $http_response_header ?? [];

    $store = json_decode((string)@file_get_contents("$dir/store.json"), true) ?: ['sessions' => [], 'events' => []];
    $wid = '';   // 寫進儲存端、含會員資料的那個 id（瀏覽器若留著 cookie，帶的就是它）
    foreach ($store['events'] as $e) { if ($e[0] === 'write' && $e[2] === true) { $wid = $e[1]; } }

    $h2 = []; $who = null;
    if ($wid !== '') {
        $ctx2 = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true,
            'header' => 'Cookie: ' . TB_SESSION_NAME . "=$wid\r\n"]]);
        $who = json_decode((string)@file_get_contents("http://127.0.0.1:$port/__whoami", false, $ctx2), true);
        $h2 = $http_response_header ?? [];
    }
    $store2 = json_decode((string)@file_get_contents("$dir/store.json"), true) ?: ['sessions' => [], 'events' => []];

    proc_terminate($proc); proc_close($proc);
    array_map('unlink', glob("$dir/nonce/*") ?: []); @rmdir("$dir/nonce");
    foreach (['key', 'store.json', 'server.log'] as $f) { @unlink("$dir/$f"); } @rmdir($dir);
    preg_match('/代碼：([a-z-]+)/u', $body, $m);
    return ['h1' => $h1, 'code_shown' => $m[1] ?? '', 'wid' => $wid, 'store' => $store, 'who' => $who, 'store2' => $store2];
}

function sfr_status(array $h): int { return preg_match('#^HTTP/\S+ (\d{3})#', $h[0] ?? '', $m) ? (int)$m[1] : 0; }
function sfr_headers(array $h, string $name): array {
    $o = [];
    foreach ($h as $l) { if (stripos($l, $name . ':') === 0) { $o[] = trim(substr($l, strlen($name) + 1)); } }
    return $o;
}
/** 瀏覽器照順序處理 Set-Cookie 之後，TBV4SESS 剩什麼：null＝沒被設定過／'' ＝被撤掉／其他＝存活的值 */
function sfr_final_session_cookie(array $h): ?string {
    $v = null;
    foreach (sfr_headers($h, 'Set-Cookie') as $c) {
        if (stripos($c, TB_SESSION_NAME . '=') !== 0) { continue; }
        $val = (string)substr(explode(';', $c, 2)[0], strlen(TB_SESSION_NAME) + 1);
        $expired = preg_match('/;\s*Max-Age=0\b/i', $c) === 1 || $val === '' || $val === 'deleted';
        $v = $expired ? '' : $val;
    }
    return $v;
}
/**
 * 嚴格版（大沈 12/30 對 82428f6 的附註）：回應裡最後一個 TBV4SESS 的 Set-Cookie 必須同時
 * ①名稱與登入 cookie 相同（TB_SESSION_NAME）②Max-Age=0 或 Expires 在過去 ③Path=/（與登入時發的 cookie 同 path，瀏覽器才會刪到同一個）。
 * 回傳空字串＝符合；否則回不符合的原因。
 */
function sfr_session_cookie_revoked_strict(array $h): string {
    $last = null;
    foreach (sfr_headers($h, 'Set-Cookie') as $c) {
        if (strpos($c, TB_SESSION_NAME . '=') === 0) { $last = $c; }   // 名稱大小寫也要一樣
    }
    if ($last === null) { return '沒有 ' . TB_SESSION_NAME . ' 的 Set-Cookie'; }
    $attrs = []; $parts = array_map('trim', explode(';', $last));
    array_shift($parts);
    foreach ($parts as $a) { $kv = explode('=', $a, 2); $attrs[strtolower($kv[0])] = $kv[1] ?? ''; }
    $maxAge0 = array_key_exists('max-age', $attrs) && (int)$attrs['max-age'] <= 0 && preg_match('/^-?\d+$/', $attrs['max-age']) === 1;
    $exp = isset($attrs['expires']) ? strtotime($attrs['expires']) : false;
    $expPast = $exp !== false && $exp < time();
    if (!$maxAge0 && !$expPast) { return '最後一個 ' . TB_SESSION_NAME . ' 沒有 Max-Age=0 也沒有過去的 Expires'; }
    if (($attrs['path'] ?? null) !== '/') { return '最後一個 ' . TB_SESSION_NAME . ' 的 Path 不是 /（' . var_export($attrs['path'] ?? null, true) . '）'; }
    return '';
}
function sfr_has_u(array $store): bool {
    foreach ($store['sessions'] as $d) { if (str_contains((string)$d, 'u|')) { return true; } }
    return false;
}
function sfr_show(array $h): void {
    foreach ($h as $l) { if (preg_match('#^(HTTP/|Location:|Set-Cookie:)#i', $l)) { echo '    < ' . preg_replace('/(TBV4SESS=)[0-9a-zA-Z,-]{8,}/', '$1<id>', $l) . "\n"; } }
}

echo "root: $root\n";
// ---- 對照組：不注入失敗 ----
$r = sfr_run($root, 'ok');
echo "[ok] callback 回應標頭：\n"; sfr_show($r['h1']);
$chk(sfr_status($r['h1']) === 303 && count(sfr_headers($r['h1'], 'Location')) === 1, 'ok：303 且有 Location', 'status ' . sfr_status($r['h1']));
$chk(($r['who']['logged'] ?? null) === true, 'ok：下一次請求帶同一個 cookie → 已登入（證明這個測試看得到登入狀態）');

// ---- 寫入成功、讀回暫時失敗、之後恢復 ----
$r = sfr_run($root, 'readback');
echo "[readback] callback 回應標頭：\n"; sfr_show($r['h1']);
echo '[readback] 儲存端事件：' . implode(' → ', array_map(fn($e) => $e[0] . (isset($e[2]) ? ($e[2] ? '(含會員)' : '(空)') : ''), $r['store']['events'])) . "\n";
echo '[readback] 下一次請求 /__whoami：' . json_encode($r['who'], JSON_UNESCAPED_UNICODE) . "\n";
$readFailed = false; $wroteU = false;
foreach ($r['store']['events'] as $e) { if ($e[0] === 'read-fail') { $readFailed = true; } if ($e[0] === 'write' && $e[2] === true) { $wroteU = true; } }
$chk($wroteU && $readFailed, 'readback：會員資料真的寫進儲存端、讀回真的失敗了一次（失敗點有被觸發）');
$chk(sfr_status($r['h1']) === 503, 'readback：callback 回 503', 'status ' . sfr_status($r['h1']));
$chk(sfr_headers($r['h1'], 'Location') === [], 'readback：沒有 Location（不回跳）');
$chk(sfr_final_session_cookie($r['h1']) === '', 'readback：回應帶撤掉 TBV4SESS 的 Set-Cookie，且沒有存活的 TBV4SESS',
     'final=' . var_export(sfr_final_session_cookie($r['h1']), true));
$why = sfr_session_cookie_revoked_strict($r['h1']);
$chk($why === '', 'readback：最後一個 TBV4SESS Set-Cookie 同名、Max-Age=0 或過去的 Expires、且 Path=/（大沈附註）', $why);
$chk(!sfr_has_u($r['store']), 'readback：callback 結束時儲存端已沒有會員資料（那筆被刪）');
$chk($r['wid'] !== '' && ($r['who']['logged'] ?? null) === false, 'readback：儲存端恢復後，下一次請求帶同一個 cookie → 訪客');
$chk(!sfr_has_u($r['store2']), 'readback：下一次請求之後儲存端仍沒有會員資料');
$chk($r['code_shown'] === 'session-write', 'readback：頁面代碼 session-write', $r['code_shown']);

echo "auth session-revoke: pass $pass, fail $fail\n";
exit($fail === 0 ? 0 : 1);
