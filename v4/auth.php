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

function tb_auth_set_state_cookie(string $value, int $maxAge): void {
    setcookie(TB_STATE_COOKIE, $value, ['expires' => $maxAge > 0 ? time() + $maxAge : 1, 'path' => '/auth/',
              'secure' => tb_cookie_secure(), 'httponly' => true, 'samesite' => 'Lax']);
}

/** 登入沒完成：一律回訪客頁面＋一句話；代碼只是給回報問題時對照，不含 token 內容 */
function tb_auth_fail(int $status, string $code, string $msg): never {
    error_log('tbv4 auth fail: ' . $code);
    http_response_code($status);
    tb_page_start('登入沒有完成', '', ['logged' => false], ['noindex' => true]); ?>
<h1 class="Title">登入沒有完成</h1>
<p><?= h($msg) ?></p>
<p><a class="Btn" href="<?= h(tb_login_url(TB_AUTH_DEFAULT_NEXT)) ?>">再登入一次</a> <a class="Btn Btn--soft" href="<?= h(TB_AUTH_DEFAULT_NEXT) ?>">回聖經閱讀</a></p>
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
    tb_auth_set_state_cookie($state, 600);
    http_response_code(302);
    header('Location: /web/v4sso.jsp?st=' . $state . '&next=' . rawurlencode($next));
    exit;

case '/auth/callback':
    if ($method !== 'POST') { http_response_code(405); header('Allow: POST'); exit; }
    $key = tb_auth_key();
    if ($key === null) { tb_auth_fail(503, 'disabled', '會員登入暫時停用，請稍後再試。'); }
    $state = is_string($_COOKIE[TB_STATE_COOKIE] ?? null) ? $_COOKIE[TB_STATE_COOKIE] : '';
    tb_auth_set_state_cookie('', 0);   // state 只用一次：不論成敗都清掉
    $r = tb_tbt_verify($_POST['tbt'] ?? null, $key, $state, time());
    if (!$r['ok']) {
        $msg = match ($r['err']) {
            'expired', 'future' => '登入連結已經過期（超過一分鐘），請再登入一次。',
            'state' => '登入流程對不上（可能開了兩個視窗，或是從別的網站點進來），請從本站再按一次登入。',
            default => '登入資料不正確，請再登入一次。',
        };
        tb_auth_fail(400, $r['err'], $msg);
    }
    $c = $r['claims'];
    if (!tb_tbt_consume_nonce($c['n'])) { tb_auth_fail(400, 'replay', '這個登入連結已經用過了，請再登入一次。'); }
    if (!tb_session_start(true)) { tb_auth_fail(503, 'session', '系統忙碌中，請稍後再試。'); }
    session_regenerate_id(true);   // 防 session fixation：登入一律換新 id
    $now = time();
    $_SESSION = ['u' => $c['u'], 'nm' => $c['nm'], 'at' => $now, 'last' => $now, 'csrf' => bin2hex(random_bytes(16))];
    session_write_close();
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
