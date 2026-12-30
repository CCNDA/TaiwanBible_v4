<?php
// v4 登入 callback 的 session 失敗點整合測試（大沈 12/29 二審）：真的跑 v4/auth.php 的 /auth/callback，
// 用自訂 session handler 讓 PHP 內建的 session_regenerate_id／session_write_close 真的回 false，
// 確認回 503、不回跳、儲存端沒有會員資料。不需要資料庫、nginx、正式金鑰。
//   php tests/run_auth_session_fail.php            跑全部情境（每個情境另開一個 php 行程）
//   php tests/run_auth_session_fail.php <情境>      內部用：ok／regen／write
declare(strict_types=1);

if (($argv[1] ?? '') === '') {
    $pass = 0; $fail = 0;
    $chk = function (bool $c, string $name) use (&$pass, &$fail): void {
        if ($c) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name\n"; }
    };
    foreach (['ok', 'regen', 'write'] as $mode) {
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $mode . ' 2>/dev/null');
        $line = '';
        foreach (explode("\n", (string)$out) as $l) { if (str_starts_with($l, 'RESULT ')) { $line = substr($l, 7); } }
        $r = json_decode($line, true);
        if (!is_array($r)) { $chk(false, "{$mode}：沒有拿到結果（輸出 " . strlen((string)$out) . " bytes）"); continue; }
        if ($mode === 'ok') {
            $chk($r['code'] === 303, 'ok：兩步都成功 → 303 回跳');
            $chk($r['stored_u'] === true, 'ok：儲存端有會員資料');
        } else {
            $label = $mode === 'regen' ? '換 session ID 失敗' : '寫回 session 失敗';
            $chk(($mode === 'regen' ? $r['regen_ret_false'] : $r['write_failed']) === true, "{$mode}：失敗點真的被觸發（{$label}）");
            $chk($r['code'] === 503, "{$mode}：{$label} → 503（不是 303）");
            $chk($r['stored_u'] === false, "{$mode}：{$label} → 儲存端沒有會員資料");
            $chk($r['page_relogin'] === true, "{$mode}：{$label} → 頁面有「請重新登入」與再登入按鈕");
            $chk($r['code_shown'] === 'session-' . $mode, "{$mode}：頁面代碼是 session-$mode");
        }
    }
    echo "auth session-fail: pass $pass, fail $fail\n";
    exit($fail === 0 ? 0 : 1);
}

// ---- 單一情境（子行程）----
$mode = $argv[1];
define('SF_MODE', $mode);
$tmp = sys_get_temp_dir() . '/tbv4sf_' . getmypid();
@mkdir($tmp, 0700); @mkdir("$tmp/nonce", 0700);
$key = random_bytes(32);
file_put_contents("$tmp/key", bin2hex($key) . "\n");
putenv("TBV4_TBT_KEY_FILE=$tmp/key");
putenv("TBV4_TBT_NONCE_DIR=$tmp/nonce");

final class SfHandler implements SessionHandlerInterface {
    public static array $store = [];
    public static bool $destroyFailed = false;
    public static bool $writeFailed = false;
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return self::$store[$id] ?? ''; }
    public function write(string $id, string $data): bool {
        if (SF_MODE === 'write' && $data !== '') { self::$writeFailed = true; return false; }
        self::$store[$id] = $data; return true;
    }
    public function destroy(string $id): bool {
        if (SF_MODE === 'regen') { self::$destroyFailed = true; return false; }
        unset(self::$store[$id]); return true;
    }
    public function gc(int $max): int|false { return 0; }
}
session_set_save_handler(new SfHandler(), false);

register_shutdown_function(function () use ($tmp): void {
    $page = (string)ob_get_clean();
    $storedU = false;
    foreach (SfHandler::$store as $d) { if (str_contains($d, 'u|')) { $storedU = true; } }
    preg_match('/代碼：([a-z-]+)/u', $page, $m);
    echo 'RESULT ' . json_encode([
        'code' => http_response_code(),
        'stored_u' => $storedU,
        'regen_ret_false' => SfHandler::$destroyFailed,
        'write_failed' => SfHandler::$writeFailed,
        'page_relogin' => str_contains($page, '請重新登入') && str_contains($page, '/auth/login?next='),
        'code_shown' => $m[1] ?? '',
    ], JSON_UNESCAPED_UNICODE) . "\n";
    array_map('unlink', glob("$tmp/nonce/*") ?: []); @rmdir("$tmp/nonce"); @unlink("$tmp/key"); @rmdir($tmp);
});

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/auth/callback';
$_SERVER['HTTP_HOST'] = '127.0.0.1:8093';
$_SERVER['TB_ENV'] = 'test';
require_once __DIR__ . '/../v4/inc/auth.php';
$st = bin2hex(random_bytes(16));
$_COOKIE[TB_STATE_COOKIE] = $st . '-' . time();
$_POST['tbt'] = tb_tbt_sign(['v' => 1, 'aud' => 'tbv4', 'u' => 'v4sso_t1', 'nm' => '登入測試', 's' => $st,
                             'x' => '/chapter/JHN/3', 't' => time(), 'n' => bin2hex(random_bytes(16))], $key);
ob_start();
require __DIR__ . '/../v4/auth.php';
