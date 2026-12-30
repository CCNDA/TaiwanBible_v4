<?php
// v4 登入（inc/auth.php）單元測試：php tests/run_auth_unit.php
// 不需要資料庫、不需要正式金鑰（用測試內產生的隨機金鑰），nonce 目錄用暫存目錄。
declare(strict_types=1);
require __DIR__ . '/../v4/inc/auth.php';
function tb_asset(string $f): string { return '/assets/' . $f; }   // layout.php 的同名函式（這裡不載入版面）

$pass = 0; $fail = 0;
function ok(bool $c, string $name): void {
    global $pass, $fail;
    if ($c) { $pass++; } else { $fail++; echo "FAIL $name\n"; }
}

$key = random_bytes(32);
$other = random_bytes(32);
$now = 1798000000;
$st = bin2hex(random_bytes(16));
$base = ['v' => 1, 'aud' => 'tbv4', 'u' => 'v4sso_t1', 'nm' => '登入測試', 's' => $st, 'x' => '/chapter/JHN/3?v=NCV',
         't' => $now, 'n' => bin2hex(random_bytes(16))];
$err = fn(array $r) => $r['ok'] ? 'ok' : $r['err'];

// 正向
$r = tb_tbt_verify(tb_tbt_sign($base, $key), $key, $st, $now);
ok($r['ok'] && $r['claims']['u'] === 'v4sso_t1' && $r['claims']['x'] === '/chapter/JHN/3?v=NCV' && $r['claims']['nm'] === '登入測試', '正向：合法 token 通過');
ok(tb_tbt_verify(tb_tbt_sign($base, $key), $key, $st, $now + 60)['ok'], '正向：第 60 秒仍有效');
ok(tb_tbt_verify(tb_tbt_sign($base, $key), $key, $st, $now - 5)['ok'], '正向：簽發時間快 5 秒以內可接受');
ok(tb_tbt_verify(tb_tbt_sign(['nm' => ''] + $base, $key), $key, $st, $now)['ok'], '正向：顯示名空白可接受');

// 竄改
$tok = tb_tbt_sign($base, $key);
[$p, $s] = explode('.', $tok);
$evil = tb_b64u_enc(json_encode(['u' => 'admin'] + $base, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
ok($err(tb_tbt_verify($evil . '.' . $s, $key, $st, $now)) === 'sig', '竄改：換 payload（改帳號）沿用舊簽章 → sig');
$s2 = $s; $s2[5] = $s2[5] === 'A' ? 'B' : 'A';
ok($err(tb_tbt_verify($p . '.' . $s2, $key, $st, $now)) === 'sig', '竄改：簽章改一個字 → sig');
ok($err(tb_tbt_verify(tb_tbt_sign($base, $other), $key, $st, $now)) === 'sig', '竄改：別把金鑰簽的（例：愛諾園那把）→ sig');
ok($err(tb_tbt_verify($p . '.' . $s . 'A', $key, $st, $now)) === 'format', '竄改：簽章長度不對 → format');
ok($err(tb_tbt_verify($p . '=.' . $s, $key, $st, $now)) === 'format', '竄改：帶補位 = → format');
ok($err(tb_tbt_verify($p . '.' . $s . '.x', $key, $st, $now)) === 'format', '竄改：三段 → format');
ok($err(tb_tbt_verify('', $key, $st, $now)) === 'format', '空 token → format');
ok($err(tb_tbt_verify(['a'], $key, $st, $now)) === 'format', '陣列參數（tbt[]=）→ format');
ok($err(tb_tbt_verify(str_repeat('A', 3000), $key, $st, $now)) === 'format', '超長 → format');
ok($err(tb_tbt_verify(tb_tbt_sign(['aud' => 'loveuno'] + $base, $key), $key, $st, $now)) === 'aud', 'aud 不是 tbv4 → aud');
ok($err(tb_tbt_verify(tb_tbt_sign(['v' => 2] + $base, $key), $key, $st, $now)) === 'ver', '版本不是 1 → ver');
ok($err(tb_tbt_verify(tb_tbt_sign(['t' => (string)$now] + $base, $key), $key, $st, $now)) === 'time', 't 是字串 → time');
$pj = tb_b64u_enc('not json');
ok($err(tb_tbt_verify($pj . '.' . tb_b64u_enc(hash_hmac('sha256', $pj, $key, true)), $key, $st, $now)) === 'json', 'payload 不是 JSON（簽章對）→ json');

// 過期
ok($err(tb_tbt_verify(tb_tbt_sign($base, $key), $key, $st, $now + 61)) === 'expired', '過期：第 61 秒 → expired');
ok($err(tb_tbt_verify(tb_tbt_sign($base, $key), $key, $st, $now + 86400)) === 'expired', '過期：一天後 → expired');
ok($err(tb_tbt_verify(tb_tbt_sign($base, $key), $key, $st, $now - 6)) === 'future', '簽發時間在未來 6 秒 → future');

// state（防 login CSRF：別人用自己帳號簽的 token 塞給受害者）
ok($err(tb_tbt_verify(tb_tbt_sign($base, $key), $key, bin2hex(random_bytes(16)), $now)) === 'state', 'state 與 cookie 不同 → state');
ok($err(tb_tbt_verify(tb_tbt_sign($base, $key), $key, '', $now)) === 'state', '沒有 state cookie → state');
ok($err(tb_tbt_verify(tb_tbt_sign(['s' => ''] + $base, $key), $key, '', $now)) === 'state', 'token 與 cookie 都空 → state（不可兩邊都空就通過）');

// 帳號、顯示名
ok($err(tb_tbt_verify(tb_tbt_sign(['u' => ' v4sso_t1'] + $base, $key), $key, $st, $now)) === 'user', '帳號頭尾空白 → user');
ok($err(tb_tbt_verify(tb_tbt_sign(['u' => "a\nb"] + $base, $key), $key, $st, $now)) === 'user', '帳號含換行 → user');
ok($err(tb_tbt_verify(tb_tbt_sign(['u' => str_repeat('字', 65)] + $base, $key), $key, $st, $now)) === 'user', '帳號 65 字 → user');
ok(tb_tbt_verify(tb_tbt_sign(['u' => '中文帳號'] + $base, $key), $key, $st, $now)['ok'], '中文帳號可接受');
ok($err(tb_tbt_verify(tb_tbt_sign(['nm' => str_repeat('字', 81)] + $base, $key), $key, $st, $now)) === 'name', '顯示名 81 字 → name');
ok($err(tb_tbt_verify(tb_tbt_sign(['n' => 'xyz'] + $base, $key), $key, $st, $now)) === 'nonce', 'nonce 格式錯 → nonce');

// 回跳網址只能是 v4 站內路徑（即使簽章正確也要再擋一次）
foreach (['https://evil.example/', '//evil.example/chapter/', '/\\evil.example', '/web/first.jsp', '/chapter/../web/x',
          '/chapter//evil', 'javascript:alert(1)', '/chapter/%2F%2Fevil', "/chapter/\r\nX: y", '/auth/login', ''] as $bad) {
    ok($err(tb_tbt_verify(tb_tbt_sign(['x' => $bad] + $base, $key), $key, $st, $now)) === 'next', '回跳擋下：' . json_encode($bad));
}
foreach (['/chapter/', '/chapter/JHN/3', '/chapter/JHN/3?v=NCV', '/verse/JHN/3/16', '/verse/JHN/3/16/en', '/daily/', '/daily/2026-12-27'] as $good) {
    ok(tb_auth_next_ok($good) === $good, '回跳允許：' . $good);
}
ok(tb_auth_next_ok(['/chapter/']) === null, '回跳參數是陣列 → null');
ok(tb_current_next(['REQUEST_URI' => '/verse/JHN/3/16']) === '/verse/JHN/3/16', 'tb_current_next 取目前頁');
ok(tb_current_next(['REQUEST_URI' => '/web/x.jsp']) === '/chapter/', 'tb_current_next 非 v4 頁回預設');
ok(tb_login_url('/daily/') === '/auth/login?next=%2Fdaily%2F', 'tb_login_url 編碼');

// 重放：同一個 nonce 只能用一次
$dir = sys_get_temp_dir() . '/tbv4_nonce_test_' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
$n = bin2hex(random_bytes(16));
ok(tb_tbt_consume_nonce($n, $dir, $now) === true, '重放：第一次用 nonce 成功');
ok(tb_tbt_consume_nonce($n, $dir, $now) === false, '重放：第二次同一個 nonce 被拒');
ok(tb_tbt_consume_nonce('../../etc/passwd', $dir, $now) === false, 'nonce 不是 32 個十六進位 → 拒絕（不能拿來寫任意路徑）');
ok(tb_tbt_consume_nonce(bin2hex(random_bytes(16)), $dir . '/nope', $now) === false, 'nonce 目錄不存在 → 拒絕（寧可登入失敗）');
array_map('unlink', glob($dir . '/*')); rmdir($dir);

// 金鑰檔
$kf = tempnam(sys_get_temp_dir(), 'tbk');
file_put_contents($kf, bin2hex($key) . "\n");
ok(tb_auth_key($kf) === $key, '金鑰：64 hex 讀得到');
file_put_contents($kf, 'abc');
ok(tb_auth_key($kf) === null, '金鑰：格式不對 → null（登入停用）');
unlink($kf);
ok(tb_auth_key($kf) === null, '金鑰：檔案不存在 → null');

// cookie Secure
ok(tb_cookie_secure(['HTTP_HOST' => 'taiwanbible.com', 'TB_ENV' => 'prod']) === true, '正式站 cookie 一律 Secure');
ok(tb_cookie_secure(['HTTP_HOST' => '127.0.0.1:8093', 'TB_ENV' => 'test']) === false, '測試站 http 不加 Secure');
ok(tb_cookie_secure(['HTTP_HOST' => 'x', 'HTTPS' => 'on']) === true, 'https 加 Secure');

// session 到期邊界（大沈 12/29 二審）：剛好到期秒數仍有效，多 1 秒才過期
$t0 = 1798000000;
ok(tb_session_expired(['at' => $t0, 'last' => $t0 - 1799], $t0) === false, '閒置 1799 秒 → 有效');
ok(tb_session_expired(['at' => $t0, 'last' => $t0 - 1800], $t0) === false, '閒置剛好 1800 秒 → 有效');
ok(tb_session_expired(['at' => $t0, 'last' => $t0 - 1801], $t0) === true, '閒置 1801 秒 → 過期');
ok(tb_session_expired(['at' => $t0 - 43199, 'last' => $t0], $t0) === false, '登入 43199 秒（一直有在用）→ 有效');
ok(tb_session_expired(['at' => $t0 - 43200, 'last' => $t0], $t0) === false, '登入剛好 43200 秒 → 有效');
ok(tb_session_expired(['at' => $t0 - 43201, 'last' => $t0], $t0) === true, '登入 43201 秒 → 過期（就算剛剛還在用）');
ok(tb_session_expired(['at' => $t0 - 43201, 'last' => $t0 - 1801], $t0) === true, '兩個都超過 → 過期');
ok(tb_session_expired(['last' => $t0], $t0) === true, '缺 at → 過期');
ok(tb_session_expired(['at' => $t0], $t0) === true, '缺 last → 過期');

// 建立登入 session 的失敗點（大沈 12/29 二審）：注入失敗，確認不留會員資料、回代碼讓呼叫端回 503
$claims = ['u' => 'v4sso_t1', 'nm' => '登入測試'];
$calls = [];
$_SESSION = ['old' => 'x'];
$e = tb_session_login($claims, $t0, function () use (&$calls) { $calls[] = 'regen'; return false; },
                      function () use (&$calls) { $calls[] = 'write'; return true; });
ok($e === 'session-regen', '換 ID 失敗 → 回 session-regen');
ok(!isset($_SESSION['u']) && $_SESSION === [], '換 ID 失敗 → session 裡沒有會員資料（連舊資料也清掉）');
ok($calls === ['regen'], '換 ID 失敗 → 不往下寫回');

$calls = [];
$_SESSION = [];
$e = tb_session_login($claims, $t0, function () use (&$calls) { $calls[] = 'regen'; return true; },
                      function () use (&$calls) { $calls[] = 'write'; return false; },
                      function (string $id) use (&$calls) { $calls[] = 'revoke'; tb_session_discard(); return true; });
ok($e === 'session-write', '寫回失敗 → 回 session-write');
ok($_SESSION === [], '寫回失敗 → 記憶體裡的會員資料清掉');
ok($calls === ['regen', 'write', 'revoke'], '寫回／讀回失敗 → 換 ID、寫回之後一定呼叫撤銷（刪儲存端＋撤 cookie，大沈 12/30 三審）');

$_SESSION = [];
$e = tb_session_login($claims, $t0, fn() => true, fn() => true);
ok($e === null && $_SESSION['u'] === 'v4sso_t1' && $_SESSION['nm'] === '登入測試'
   && $_SESSION['at'] === $t0 && $_SESSION['last'] === $t0 && preg_match('/^[0-9a-f]{32}$/', $_SESSION['csrf']) === 1,
   '兩步都成功 → 寫入會員資料（at＝last＝登入時間、csrf 32 hex）');
ok(tb_session_expired($_SESSION, $t0 + 1800) === false && tb_session_expired($_SESSION, $t0 + 1801) === true,
   '剛登入的 session：1800 秒內不動仍有效、1801 秒過期');
$_SESSION = [];

// 同一個瀏覽器多個視窗同時登入（小薇 12/30 驗收第 5 點）：state 清單
$sa = str_repeat('a', 32); $sb = str_repeat('b', 32); $sc = str_repeat('c', 32);
$T = 1800000000; $c1 = fn(string $s, int $t) => "$s-$t";
ok(tb_auth_states($c1($sa, $T), $T) === [$sa => $T], 'state 清單：一筆（state-秒數）');
ok(tb_auth_states($sa, $T) === [], 'state 清單：沒帶時間的不收');
ok(tb_auth_states($c1($sa, $T) . '.' . $c1($sb, $T + 1), $T + 1) === [$sa => $T, $sb => $T + 1], 'state 清單：點分隔兩筆、各帶自己的時間');
ok(tb_auth_states($c1($sa, $T - 9) . '.XYZ.' . $c1($sa, $T) . '.' . $c1($sb, $T) . '.' . $c1(strtoupper($sc), $T) . ".$sc-123", $T) === [$sa => $T - 9, $sb => $T],
   'state 清單：格式不對的丟掉、重複的只認第一筆（不能靠重複延長）');
ok(tb_auth_states(null, $T) === [] && tb_auth_states('', $T) === [] && tb_auth_states(['x'], $T) === [] && tb_auth_states(str_repeat($c1($sa, $T) . '.', 20), $T) === [],
   'state 清單：沒有／空字串／非字串／過長 → 空清單');
ok(tb_auth_states($c1($sa, $T), $T + 599) === [$sa => $T] && tb_auth_states($c1($sa, $T), $T + 600) === [] && tb_auth_states($c1($sa, $T + 1), $T) === [],
   'state 到期：599 秒仍收、600 秒不收；時間在未來的不收');
$many = []; for ($i = 0; $i < 7; $i++) { $many[sprintf('%032x', $i + 1)] = $T; }
$j5 = array_slice($many, -5, null, true);
ok(tb_auth_states(tb_auth_states_cookie($many)[0], $T) === $j5, 'state 清單：超過 5 個只留最新 5 個');
ok(tb_auth_states(tb_auth_states_cookie(['12345678901234567890123456789012' => $T])[0], $T) === ['12345678901234567890123456789012' => $T], 'state 清單：全是數字的 state 也對（鍵不會變型別）');
ok(tb_auth_states_add([$sa => $T], $sb, $T + 60) === [$sa => $T, $sb => $T + 60], '加 state：放在最後、前一個視窗的留著且時間不動');
ok(tb_auth_states_add([$sa => $T, $sb => $T], $sa, $T + 5) === [$sb => $T, $sa => $T + 5], '加 state：重複的移到最後');
ok(tb_auth_states_add($j5, $sa, $T) === array_slice($j5, 1, null, true) + [$sa => $T], '加 state：滿 5 個丟最舊的');
ok(tb_auth_states_remove([$sa => $T, $sb => $T], $sa) === [$sb => $T] && tb_auth_states_remove([$sa => $T], $sc) === [$sa => $T], '拿掉 state：只拿掉用過的那個');
ok(tb_auth_states_cookie([]) === ['', 1] && tb_auth_states_cookie([$sa => $T, $sb => $T + 60]) === [$c1($sa, $T) . '.' . $c1($sb, $T + 60), $T + 660], 'cookie：到期＝最晚那筆＋600；空清單刪 cookie');
// 大沈 12/30 的情境：0 秒開 A、60 秒開 B、590 秒完成 B、700 秒才送 A
$l = tb_auth_states_add([], $sa, $T);
$l = tb_auth_states_add(tb_auth_states(tb_auth_states_cookie($l)[0], $T + 60), $sb, $T + 60);
$l = tb_auth_states_remove(tb_auth_states(tb_auth_states_cookie($l)[0], $T + 590), $sb);
ok($l === [$sa => $T] && tb_auth_states_cookie($l)[1] === $T + 600, '590 秒完成 B：A 的截止時間仍是第 600 秒，沒有被延長');
ok(tb_auth_states(tb_auth_states_cookie($l)[0], $T + 700) === [], '第 700 秒：A 已過期（就算瀏覽器還把 cookie 送來）');
$tA = tb_tbt_sign(['s' => $sa, 'x' => '/chapter/JHN/3'] + $base, $key);
ok(tb_auth_claimed($tA) === ['s' => $sa, 'x' => '/chapter/JHN/3'], '未驗簽讀 s／x：正常 token');
ok(tb_auth_claimed(tb_tbt_sign(['s' => 'zz', 'x' => 'https://evil.example/'] + $base, $other)) === ['s' => null, 'x' => null],
   '未驗簽讀 s／x：s 格式錯 → null、x 不在白名單 → null');
ok(tb_auth_claimed('') === ['s' => null, 'x' => null] && tb_auth_claimed('!!.x') === ['s' => null, 'x' => null] && tb_auth_claimed(null) === ['s' => null, 'x' => null],
   '未驗簽讀 s／x：空／壞格式／非字串 → 都 null');
// 交錯：A、B 兩個 state 都在清單裡，各自的 token 都驗得過、互相不能頂替
$tB = tb_tbt_sign(['s' => $sb, 'x' => '/daily/', 'n' => bin2hex(random_bytes(16))] + $base, $key);
$list = tb_auth_states_add(tb_auth_states_add([], $sa, $now), $sb, $now);
$pick = fn(string $t, array $l) => (($c = tb_auth_claimed($t)['s']) !== null && isset($l[$c])) ? $c : '';
ok(tb_tbt_verify($tA, $key, $pick($tA, $list), $now)['ok'] && tb_tbt_verify($tA, $key, $pick($tA, $list), $now)['claims']['x'] === '/chapter/JHN/3',
   '交錯：A 的 token 用 A 的 state 驗過、回跳 A 的頁');
$list = tb_auth_states_remove($list, $sa);
ok(tb_tbt_verify($tB, $key, $pick($tB, $list), $now)['ok'] && tb_tbt_verify($tB, $key, $pick($tB, $list), $now)['claims']['x'] === '/daily/',
   '交錯：A 用掉後 B 仍在清單裡，B 的 token 驗過、回跳 B 的頁');
ok($err(tb_tbt_verify($tA, $key, $pick($tA, $list), $now)) === 'state', '交錯：A 的 state 已用掉 → A 的 token 再來是 state（不會借 B 的 state 過關）');
$forged = tb_tbt_sign(['s' => $sb] + $base, $other);
ok($err(tb_tbt_verify($forged, $key, $pick($forged, $list), $now)) === 'sig', '交錯：宣稱 B 的 state 但簽章錯 → sig（挑 state 不等於信任 token）');

// callback 接線（靜態檢查）：auth.php 必須用 tb_session_login 的結果決定 503，且回跳在檢查之後
$src = file_get_contents(__DIR__ . '/../v4/auth.php');
$pLogin = strpos($src, '$serr = tb_session_login(');
$pFail = strpos($src, "if (\$serr !== null) { tb_auth_fail(503,");
$pRedir = strpos($src, "http_response_code(303);\n    header('Location: ' . \$c['x']);");
ok($pLogin !== false && $pFail !== false && $pRedir !== false && $pLogin < $pFail && $pFail < $pRedir,
   'auth.php：先檢查 tb_session_login 回傳、失敗 503，之後才 303 回跳');
ok(substr_count($src, 'session_regenerate_id') === 0 && substr_count($src, 'session_write_close();' . "\n    http_response_code(303)") === 0,
   'auth.php：callback 不再直接呼叫 session_regenerate_id／忽略回傳的 session_write_close');

$pS = strpos($src, '$claimed = tb_auth_claimed($tbt);');
$pV = strpos($src, '$r = tb_tbt_verify($tbt, $key, $state, time());');
ok($pS !== false && $pV !== false && $pS < $pV && str_contains($src, 'isset($states[$claimed[\'s\']])')
   && str_contains($src, 'tb_auth_states_add(tb_auth_states($_COOKIE[TB_STATE_COOKIE] ?? null, $now), $state, $now)'),
   'auth.php：/auth/login 加進清單不蓋掉；callback 只拿清單裡有的 state 去驗');

echo "auth unit: pass $pass, fail $fail\n";
exit($fail === 0 ? 0 : 1);
