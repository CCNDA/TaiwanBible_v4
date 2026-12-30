<?php
// v4 會員登入入口：nginx 把 /auth/login、/auth/callback、/auth/logout 交到這裡（deploy/nginx/）。做法說明在 inc/auth.php 開頭與 docs/v4_login_sso.md。
declare(strict_types=1);
define('TB_FRONT', true);
require __DIR__ . '/inc/db.php';   // 只用到 h()；不連資料庫
require __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/auth.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

/** 寫回進行中的 state 清單（各筆保留原本的截止時間）；清單空了就刪掉 cookie */
function tb_auth_set_states(array $states): void {
    [$v, $exp] = tb_auth_states_cookie($states);
    setcookie(TB_STATE_COOKIE, $v, ['expires' => $exp, 'path' => '/auth/',
              'secure' => tb_cookie_secure(), 'httponly' => true, 'samesite' => 'Lax']);
}

/** 登入沒完成：一律回訪客頁面＋一句話；代碼只是給回報問題時對照，不含 token 內容。$retry＝「再登入一次」之後要回到的 v4 頁（過白名單，壞的用預設） */
function tb_auth_fail(int $status, string $code, string $msg, ?string $retry = null): never {
    $retry = tb_auth_next_ok($retry) ?? TB_AUTH_DEFAULT_NEXT;
    error_log('tbv4 auth fail: ' . $code);
    http_response_code($status);
    tb_page_start('登入沒有完成', '', ['logged' => false], ['noindex' => true]); ?>
<h1 class="Title">登入沒有完成</h1>
<p><?= h($msg) ?></p>
<p><a class="Btn" href="<?= h(tb_login_url($retry)) ?>">再登入一次</a> <a class="Btn Btn--soft" href="<?= h($retry) ?>">回聖經閱讀</a></p>
<p class="Nav-ver">代碼：<?= h($code) ?></p>
<?php tb_page_end();
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

switch ($path) {
case '/auth/login':
    if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); header('Allow: GET, HEAD'); exit; }
    $next = tb_auth_next_ok($_GET['next'] ?? null) ?? TB_AUTH_DEFAULT_NEXT;
    if (tb_auth_key() === null) { tb_auth_fail(503, 'disabled', '會員登入暫時停用，請稍後再試。'); }
    $state = bin2hex(random_bytes(16));
    // 加進清單、不蓋掉：同一個瀏覽器另一個視窗正在登入的 state 要留著（小薇 12/30 驗收第 5 點）
    $now = time();
    tb_auth_set_states(tb_auth_states_add(tb_auth_states($_COOKIE[TB_STATE_COOKIE] ?? null, $now), $state, $now));
    http_response_code(302);
    header('Location: /web/v4sso.jsp?st=' . $state . '&next=' . rawurlencode($next));
    exit;

case '/auth/callback':
    if ($method !== 'POST') { http_response_code(405); header('Allow: POST'); exit; }
    $key = tb_auth_key();
    if ($key === null) { tb_auth_fail(503, 'disabled', '會員登入暫時停用，請稍後再試。'); }
    // 舊站找不到這次登入的 st→next（超過 30 分鐘、被擠出、舊站 session 換了）：舊站不簽 token，只送 err=pending 過來顯示失敗頁
    if (!isset($_POST['tbt']) && ($_POST['err'] ?? null) === 'pending') {
        tb_auth_fail(400, 'pending', '找不到這次登入的紀錄（可能在登入頁停留太久），請再登入一次。');
    }
    $tbt = $_POST['tbt'] ?? null;
    $claimed = tb_auth_claimed($tbt);   // 未驗簽，只用來挑 state 與失敗頁的回跳頁
    $states = tb_auth_states($_COOKIE[TB_STATE_COOKIE] ?? null, time());
    $state = ($claimed['s'] !== null && isset($states[$claimed['s']])) ? $claimed['s'] : '';
    // 用到的那個 state 只用一次：不論成敗都從清單拿掉；其他視窗進行中的 state 留著
    if ($state !== '') { tb_auth_set_states(tb_auth_states_remove($states, $state)); }
    $r = tb_tbt_verify($tbt, $key, $state, time());
    if (!$r['ok']) {
        $msg = match ($r['err']) {
            'expired', 'future' => '登入連結已經過期（超過一分鐘），請再登入一次。',
            'state' => '登入流程對不上（可能在登入頁停留太久，或是從別的網站點進來），請從本站再按一次登入。',
            default => '登入資料不正確，請再登入一次。',
        };
        tb_auth_fail(400, $r['err'], $msg, $claimed['x']);
    }
    $c = $r['claims'];
    if (!tb_tbt_consume_nonce($c['n'])) { tb_auth_fail(400, 'replay', '這個登入連結已經用過了，請再登入一次。', $c['x']); }
    if (!tb_session_start(true)) { tb_auth_fail(503, 'session', '系統忙碌中，請稍後再試。', $c['x']); }
    // 換新 id（防 session fixation）→ 寫會員資料 → 寫回；任一步失敗都不回跳、不留會員資料（大沈 12/29 二審）
    $serr = tb_session_login($c, time());
    if ($serr !== null) { tb_auth_fail(503, $serr, '登入沒有完成（系統暫時無法建立登入狀態），請重新登入。', $c['x']); }
    http_response_code(303);
    header('Location: ' . $c['x']);
    exit;

case '/auth/logout':
    if ($method !== 'POST') { http_response_code(405); header('Allow: POST'); exit; }
    $ok = false;
    if (tb_session_start(false)) {
        $tok = $_POST['csrf'] ?? '';
        $ok = is_string($tok) && isset($_SESSION['csrf']) && $tok !== '' && hash_equals((string)$_SESSION['csrf'], $tok);
        if ($ok) {
            $_SESSION = [];
            session_destroy();
            setcookie(TB_SESSION_NAME, '', ['expires' => 1, 'path' => '/', 'secure' => tb_cookie_secure(),
                      'httponly' => true, 'samesite' => 'Lax']);
        } else {
            session_write_close();
        }
    }
    if (!$ok) { http_response_code(403); echo '<p>登出要從本站頁面按「登出」。</p>'; exit; }
    // 登入是舊站給的，所以一起登出舊站（舊站 logout.jsp 也會清掉 path=/ 的 cookie）；不然再按登入會直接用舊站的登入狀態回來
    http_response_code(303);
    header('Location: /web/logout.jsp');
    exit;

default:
    http_response_code(404);
    exit;
}
