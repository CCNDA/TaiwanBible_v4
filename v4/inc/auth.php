<?php
// v4 會員登入（乙：舊站當身分來源）。票 1221671980614421，熊哥 12/26 按 v4login:yi。
// 流程：
//   1. v4「登入」→ /auth/login?next=<v4 頁>：產生 state（亂數）【加進】cookie tbv4_st（只送 /auth/），轉 /web/v4sso.jsp?st=&next=
//      tbv4_st 存「進行中的 state 清單」（點分隔、每筆帶自己的按登入時間，最多 TB_STATE_MAX 個），同一個瀏覽器開好幾個視窗各按登入，彼此不會蓋掉（小薇 12/30 驗收第 5 點）
//   2. 舊站 v4sso.jsp：st→next 存進舊站 session 的對照表（以 st 為鍵）；沒登入先走舊站登入頁，st 經登入頁的 p1/v1 帶回來，
//      所以每個視窗回來都找得到自己的 next（login() 照舊處理帳號／Email／Skip 表／bcrypt／Status／每日點數）；
//      登入後簽一張 TBT（照 loveuno.jsp 的格式，aud=tbv4），用自動送出的 POST 表單交給 /auth/callback
//   3. /auth/callback：驗簽、aud、時效（60 秒）、state 在 cookie 清單裡、一次性 nonce、回跳網址白名單 → 開 v4 自己的 session
// v4 不讀不寫任何密碼、不碰 Member 表；DB 帳號維持只有經文表 SELECT。
// 🔴 金鑰與愛諾園（LOVEUNO_TBT_KEY）、台灣聖經網 SSO（ES256）、記住我（tbtk）都【分開】，是專用的一把。
// token：b64url(payload) . b64url(HMAC-SHA256(key, b64url(payload)))，無補位。
// payload：{"v":1,"aud":"tbv4","u":帳號,"nm":顯示名,"s":state,"x":回跳路徑,"t":簽發秒,"n":32 個十六進位 nonce}
declare(strict_types=1);
require_once __DIR__ . '/config.php';

const TB_AUTH_AUD = 'tbv4';
const TB_AUTH_TTL = 60;          // token 簽發後 60 秒內有效
const TB_AUTH_SKEW = 5;          // 允許簽發時間比本機快 5 秒（同一台主機，正常是 0）
const TB_AUTH_KEY_FILE = '/etc/taiwanbible-v4/tbv4_tbt.key';
const TB_AUTH_NONCE_DIR = '/var/lib/tbv4/tbt_nonce';
const TB_AUTH_NONCE_KEEP = 300;  // 用過的 nonce 至少留 300 秒（> TTL＋SKEW）
const TB_SESSION_NAME = 'TBV4SESS';
const TB_STATE_COOKIE = 'tbv4_st';
const TB_STATE_MAX = 5;          // 同一個瀏覽器同時進行中的登入最多 5 個（再多就丟最舊的）
const TB_STATE_TTL = 600;        // 每個 state 從自己按登入那刻起 10 分鐘，別的視窗不會替它延長；登入頁停太久的判定以這個為準（舊站對照表留 30 分鐘只為記原頁）
const TB_SESSION_IDLE = 1800;    // 閒置 30 分鐘登出
const TB_SESSION_MAX = 43200;    // 最長 12 小時
const TB_AUTH_DEFAULT_NEXT = '/chapter/';

/** 金鑰：64 個十六進位字 → 32 bytes；沒有或格式不對回 null（＝登入功能關閉）。不印、不記 log 內容。 */
function tb_auth_key(?string $file = null): ?string {
    $f = $file ?? (getenv('TBV4_TBT_KEY_FILE') ?: TB_AUTH_KEY_FILE);
    if (!is_file($f) || !is_readable($f)) { return null; }
    $hex = trim((string)@file_get_contents($f, false, null, 0, 200));
    if (!preg_match('/^[0-9a-fA-F]{64}$/D', $hex)) { return null; }
    return (string)hex2bin($hex);
}

/** 回跳網址白名單：只收 v4 新目錄的站內路徑（同網域、不能帶主機），其他一律 null。舊站 v4sso.jsp 用同一條規則。 */
function tb_auth_next_ok(mixed $n): ?string {
    if (!is_string($n) || $n === '' || strlen($n) > 260) { return null; }
    if (!preg_match('~^/(chapter|verse|daily)/[A-Za-z0-9/_.\-]{0,150}(\?[A-Za-z0-9=&_.\-]{0,100})?$~D', $n)) { return null; }
    if (str_contains($n, '//') || str_contains($n, '..')) { return null; }
    return $n;
}

function tb_b64u_enc(string $b): string {
    return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
}

/** 嚴格的 base64url（無補位）解碼；不合法回 null */
function tb_b64u_dec(string $s): ?string {
    if ($s === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $s) || strlen($s) % 4 === 1) { return null; }
    $r = base64_decode(strtr($s, '-_', '+/'), true);
    if ($r === false || tb_b64u_enc($r) !== $s) { return null; }   // 拒絕非正規寫法（尾端多餘位元）
    return $r;
}

/** 只給單元測試與文件範例用：正式流程的簽發在舊站 v4sso.jsp */
function tb_tbt_sign(array $claims, string $key): string {
    $p64 = tb_b64u_enc(json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    return $p64 . '.' . tb_b64u_enc(hash_hmac('sha256', $p64, $key, true));
}

/**
 * tbv4_st cookie → 進行中的 state 清單：[state => 按登入的時間（秒）]，舊的在前，最多 TB_STATE_MAX 個。
 * 每一筆是「32 個十六進位字-10 位秒數」，各自從按登入那刻起算 TB_STATE_TTL，到期就不收；
 * 別的視窗按登入或完成登入都不會替它延長（大沈 12/30 審 1fa16c3）。同一個 state 重複出現只認第一筆。
 */
function tb_auth_states(mixed $v, int $now): array {
    if (!is_string($v) || $v === '' || strlen($v) > 400) { return []; }
    $out = [];
    foreach (explode('.', $v) as $e) {
        if (!preg_match('/^([0-9a-f]{32})-([0-9]{10})$/D', $e, $m) || isset($out[$m[1]])) { continue; }
        $t = (int)$m[2];
        if ($t > $now || $now - $t >= TB_STATE_TTL) { continue; }
        $out[$m[1]] = $t;
    }
    return array_slice($out, -TB_STATE_MAX, null, true);
}

/** 清單加一個新 state（放最後；超過 TB_STATE_MAX 丟最舊的）；其他筆的時間不動 */
function tb_auth_states_add(array $states, string $new, int $now): array {
    unset($states[$new]);
    $states[$new] = $now;
    return array_slice($states, -TB_STATE_MAX, null, true);
}

/** 清單拿掉一個 state（用過就丟，不論成敗）；其他筆的時間不動 */
function tb_auth_states_remove(array $states, string $used): array {
    unset($states[$used]);
    return $states;
}

/** 清單 → [cookie 值, cookie 到期秒]；到期＝最晚按的那一筆的截止時間，空清單回 ['', 1]（刪 cookie） */
function tb_auth_states_cookie(array $states): array {
    if ($states === []) { return ['', 1]; }
    $e = [];
    foreach ($states as $s => $t) { $e[] = $s . '-' . $t; }
    return [implode('.', $e), max($states) + TB_STATE_TTL];
}

/**
 * 【未驗簽】讀 token 裡宣稱的 s 與 x，只用來①挑 cookie 清單裡的哪一個 state 拿去驗 ②失敗頁「再登入一次」回到哪一頁。
 * 真正的檢查仍在 tb_tbt_verify（簽章、state 相等）；x 一律過 tb_auth_next_ok 白名單，壞的回 null。
 */
function tb_auth_claimed(mixed $tbt): array {
    $out = ['s' => null, 'x' => null];
    if (!is_string($tbt) || $tbt === '' || strlen($tbt) > 2048) { return $out; }
    $p = tb_b64u_dec(explode('.', $tbt, 2)[0]);
    if ($p === null) { return $out; }
    $c = json_decode($p, true, 3);
    if (!is_array($c)) { return $out; }
    if (is_string($c['s'] ?? null) && preg_match('/^[0-9a-f]{32}$/D', $c['s'])) { $out['s'] = $c['s']; }
    $out['x'] = tb_auth_next_ok($c['x'] ?? null);
    return $out;
}

function tb_auth_user_ok(mixed $u): bool {
    if (!is_string($u) || $u === '' || !mb_check_encoding($u, 'UTF-8')) { return false; }
    if ($u !== trim($u) || preg_match('/[\x00-\x1F\x7F\x{2028}\x{2029}]/u', $u)) { return false; }
    return mb_strlen($u, 'UTF-8') <= 64;
}

/**
 * 驗 token（不含 nonce 是否用過；那一步在 tb_tbt_consume_nonce）。
 * 回傳 ['ok'=>true,'claims'=>…] 或 ['ok'=>false,'err'=>代碼]。代碼只給 log 與錯誤頁小字，不含 token 內容。
 */
function tb_tbt_verify(mixed $tbt, string $key, string $state, int $now): array {
    if (!is_string($tbt) || $tbt === '' || strlen($tbt) > 2048) { return ['ok' => false, 'err' => 'format']; }
    $parts = explode('.', $tbt);
    if (count($parts) !== 2) { return ['ok' => false, 'err' => 'format']; }
    [$p64, $s64] = $parts;
    $sig = tb_b64u_dec($s64);
    if ($sig === null || strlen($sig) !== 32 || tb_b64u_dec($p64) === null) { return ['ok' => false, 'err' => 'format']; }
    if (!hash_equals(hash_hmac('sha256', $p64, $key, true), $sig)) { return ['ok' => false, 'err' => 'sig']; }
    try {
        $c = json_decode((string)tb_b64u_dec($p64), true, 3, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['ok' => false, 'err' => 'json'];
    }
    if (!is_array($c) || ($c['v'] ?? null) !== 1) { return ['ok' => false, 'err' => 'ver']; }
    if (($c['aud'] ?? null) !== TB_AUTH_AUD) { return ['ok' => false, 'err' => 'aud']; }
    $t = $c['t'] ?? null;
    if (!is_int($t)) { return ['ok' => false, 'err' => 'time']; }
    if ($t > $now + TB_AUTH_SKEW) { return ['ok' => false, 'err' => 'future']; }
    if ($now - $t > TB_AUTH_TTL) { return ['ok' => false, 'err' => 'expired']; }
    $n = $c['n'] ?? null;
    if (!is_string($n) || !preg_match('/^[0-9a-f]{32}$/D', $n)) { return ['ok' => false, 'err' => 'nonce']; }
    $s = $c['s'] ?? null;
    if (!is_string($s) || !preg_match('/^[0-9a-f]{32}$/D', $s) || !preg_match('/^[0-9a-f]{32}$/D', $state)
        || !hash_equals($state, $s)) {
        return ['ok' => false, 'err' => 'state'];
    }
    if (!tb_auth_user_ok($c['u'] ?? null)) { return ['ok' => false, 'err' => 'user']; }
    $nm = $c['nm'] ?? '';
    if (!is_string($nm) || !mb_check_encoding($nm, 'UTF-8') || mb_strlen($nm, 'UTF-8') > 80) { return ['ok' => false, 'err' => 'name']; }
    $x = tb_auth_next_ok($c['x'] ?? null);
    if ($x === null) { return ['ok' => false, 'err' => 'next']; }
    return ['ok' => true, 'claims' => ['u' => $c['u'], 'nm' => $nm, 'x' => $x, 't' => $t, 'n' => $n]];
}

/**
 * 一次性 nonce：用 O_EXCL 建檔（fopen 'x'），已存在＝重放 → false。目錄不能寫也回 false（寧可登入失敗，不可讓 token 重複可用）。
 * 順手清掉超過 TB_AUTH_NONCE_KEEP 秒的舊檔（每 20 次清一次）。
 */
function tb_tbt_consume_nonce(string $n, ?string $dir = null, ?int $now = null): bool {
    $d = $dir ?? (getenv('TBV4_TBT_NONCE_DIR') ?: TB_AUTH_NONCE_DIR);
    if (!preg_match('/^[0-9a-f]{32}$/D', $n) || !is_dir($d)) { return false; }
    $now ??= time();
    $f = @fopen($d . '/' . $n, 'x');
    if ($f === false) { return false; }
    fwrite($f, (string)$now);
    fclose($f);
    if (random_int(1, 20) === 1) {
        foreach ((array)glob($d . '/' . str_repeat('[0-9a-f]', 32), GLOB_NOSORT) as $old) {
            $m = @filemtime($old);
            if ($m !== false && $now - $m > TB_AUTH_NONCE_KEEP) { @unlink($old); }
        }
    }
    return true;
}

/** cookie 是否加 Secure：正式站一律加；測試站看是不是 https（bruno-lab 127.0.0.1:8093 是 http） */
function tb_cookie_secure(?array $server = null): bool {
    $s = $server ?? $_SERVER;
    return tb_is_prod($s) || (($s['HTTPS'] ?? '') !== '' && ($s['HTTPS'] ?? '') !== 'off');
}

/**
 * 開 session。$create=false 時：瀏覽器沒帶 session cookie 就不開（訪客不產生 session 檔、也不送 Set-Cookie）。
 * 回傳是否已開。過期（閒置／最長時間）在這裡處理：清空並當成沒登入。
 */
function tb_session_start(bool $create): bool {
    if (session_status() === PHP_SESSION_ACTIVE) { return true; }
    if (!$create && !isset($_COOKIE[TB_SESSION_NAME])) { return false; }
    if (headers_sent()) { return false; }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cache_limiter', '');
    session_name(TB_SESSION_NAME);
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => tb_cookie_secure(),
                               'httponly' => true, 'samesite' => 'Lax']);
    if (!session_start()) { return false; }
    if (isset($_SESSION['u'])) {
        $now = time();
        if (tb_session_expired($_SESSION, $now)) {
            $_SESSION = [];
        } else {
            $_SESSION['last'] = $now;
        }
    }
    return true;
}

/**
 * 登入 session 是否過期。閒置剛好 TB_SESSION_IDLE 秒、或登入剛好 TB_SESSION_MAX 秒仍有效，多 1 秒才過期。
 * 缺欄位（last／at 不在）一律當過期。
 */
function tb_session_expired(array $s, int $now): bool {
    if (!isset($s['last'], $s['at'])) { return true; }
    return $now - (int)$s['last'] > TB_SESSION_IDLE || $now - (int)$s['at'] > TB_SESSION_MAX;
}

/**
 * 寫回 session 並讀回確認。
 * ⚠️ PHP 8.5 實測（bruno-lab 12/30，tests/run_auth_session_fail.php）：儲存端寫入失敗時 session_write_close()
 * 只發 warning、仍回 true，所以不能只看它的回傳值；寫完用 read_and_close 重讀同一個 id，比對帳號與 csrf 才算寫成。
 */
function tb_session_write_verified(): bool {
    $id = session_id();
    $u = $_SESSION['u'] ?? null;
    $csrf = $_SESSION['csrf'] ?? null;
    if ($id === '' || !session_write_close()) { return false; }
    if (!@session_start(['read_and_close' => true])) { return false; }
    $ok = session_id() === $id && ($_SESSION['u'] ?? null) === $u && ($_SESSION['csrf'] ?? null) === $csrf;
    if (session_status() === PHP_SESSION_ACTIVE) { session_abort(); }
    return $ok;
}

/** 放棄目前 session 的變更（不寫回）；用在登入失敗時，確保不留下會員資料 */
function tb_session_discard(): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) { session_abort(); }
}

/** 送出過期的 session cookie（同 name／path／secure／httponly／samesite，Max-Age=0），並拿掉這次回應先前發的同名 Set-Cookie */
function tb_session_expire_cookie(): void {
    if (headers_sent()) { return; }
    $keep = [];
    foreach (headers_list() as $h) {
        if (stripos($h, 'Set-Cookie:') === 0 && stripos(ltrim(substr($h, 11)), TB_SESSION_NAME . '=') !== 0) { $keep[] = $h; }
    }
    header_remove('Set-Cookie');
    foreach ($keep as $h) { header($h, false); }
    setcookie(TB_SESSION_NAME, '', ['expires' => 1, 'path' => '/', 'secure' => tb_cookie_secure(),
              'httponly' => true, 'samesite' => 'Lax']);
}

/**
 * 撤銷一個可能已寫進儲存端的登入 session（大沈 12/30 三審）：
 * 寫回成功但讀回確認失敗時，儲存端可能已經有會員資料，只清記憶體不夠 —— 下一次帶同一個 cookie 仍會是登入狀態。
 * 做法：①用同一個 id 重開 session 並 session_destroy() 刪掉儲存端那筆 ②再讀一次確認那個 id 已經沒有會員資料
 * ③送過期 cookie 叫瀏覽器丟掉這個 id。回傳儲存端是否確認已清掉（cookie 不論成敗都撤）。
 */
function tb_session_revoke(string $id): bool {
    tb_session_discard();
    $gone = false;
    if ($id !== '' && !headers_sent()) {
        session_id($id);
        $destroyed = @session_start() && @session_destroy();
        if (session_status() === PHP_SESSION_ACTIVE) { session_abort(); }
        $_SESSION = [];
        session_id($id);
        if ($destroyed && @session_start(['read_and_close' => true])) {
            // strict mode 下 id 已不存在會換一個新 id，那也代表原本那筆沒了
            $gone = session_id() !== $id || !isset($_SESSION['u']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) { session_abort(); }
        $_SESSION = [];
    }
    tb_session_expire_cookie();
    if (!$gone) { error_log('tbv4 auth: session revoke unconfirmed'); }
    return $gone;
}

/**
 * 驗過 token 之後建立登入 session：①換新 session id（防 session fixation）②寫會員資料 ③寫回儲存並讀回確認。
 * ①失敗：不寫會員資料、撤 cookie。③失敗：撤銷——刪掉儲存端那筆（可能其實已寫進去）、確認刪掉、撤 cookie。
 * 成功回 null，失敗回代碼（'session-regen'／'session-write'），呼叫端照代碼回 503 請使用者重新登入，不可回跳。
 * $regen／$write／$revoke 只給測試注入用；正式呼叫不帶，用 PHP 內建函式。
 */
function tb_session_login(array $c, int $now, ?callable $regen = null, ?callable $write = null, ?callable $revoke = null): ?string {
    $regen ??= static fn(): bool => session_regenerate_id(true);
    $write ??= 'tb_session_write_verified';
    $revoke ??= 'tb_session_revoke';
    if ($regen() !== true) {
        tb_session_discard();
        tb_session_expire_cookie();
        return 'session-regen';
    }
    $id = session_id();
    $_SESSION = ['u' => $c['u'], 'nm' => $c['nm'], 'at' => $now, 'last' => $now, 'csrf' => bin2hex(random_bytes(16))];
    if ($write() !== true) {
        $revoke($id);
        return 'session-write';
    }
    return null;
}

/** 頁面用：目前使用者。有登入時順手把快取改成 private（避免 CDN 或共用快取存到個人化頁面）。 */
function tb_user(): array {
    static $user = null;
    if ($user !== null) { return $user; }
    $user = ['logged' => false];
    if (tb_session_start(false) && isset($_SESSION['u'])) {
        $user = ['logged' => true, 'username' => (string)$_SESSION['u'],
                 'name' => (string)(($_SESSION['nm'] ?? '') !== '' ? $_SESSION['nm'] : $_SESSION['u']),
                 'csrf' => (string)($_SESSION['csrf'] ?? ''), 'points' => null,
                 'avatar' => tb_asset('avatar-demo.svg')];
        if (!headers_sent()) {
            header('Cache-Control: private, no-cache');
            header('Vary: Cookie');
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    return $user;
}

/** 目前這頁的站內網址（給「登入」帶 next）；不合白名單就回預設 */
function tb_current_next(?array $server = null): string {
    $s = $server ?? $_SERVER;
    return tb_auth_next_ok((string)($s['REQUEST_URI'] ?? '')) ?? TB_AUTH_DEFAULT_NEXT;
}

function tb_login_url(?string $next = null): string {
    return '/auth/login?next=' . rawurlencode($next ?? tb_current_next());
}
