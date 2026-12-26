<?php
// 新目錄前端控制器：nginx 把 /chapter/、/verse/、/daily/ 交到這裡（deploy/nginx/），依路徑分派到 pages/。
// 正式版面（noindex／GA4 依環境、canonical、/assets/ 資源）在 inc/layout.php 的「新目錄模式」。
declare(strict_types=1);
define('TB_FRONT', true);
require __DIR__ . '/inc/routes.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/layout.php';

/** 站內 404 頁：狀態碼 404、noindex、不給 canonical */
function tb_not_found(): never {
    http_response_code(404);
    header('Cache-Control: no-cache');
    tb_page_start('找不到這一頁', '', tb_guest(), ['noindex' => true]); ?>
<h1 class="Title">找不到這一頁</h1>
<p>網址可能打錯了、經文的章節超出範圍，或這一頁已經移動。</p>
<p><a class="Btn Btn--soft" href="<?= h(tb_url_chapter_index()) ?>">回聖經閱讀</a> <a class="Btn Btn--soft" href="<?= h(tb_url_daily()) ?>">今天的每日經文</a></p>
<?php tb_page_end();
    exit;
}

/** 同一頁的其他寫法 → 301 到正規網址（與 legacy.php 同樣給 1 小時快取） */
function tb_redirect_canonical(string $to): never {
    http_response_code(301);
    header('Location: ' . $to);
    header('Cache-Control: public, max-age=3600');
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$route = tb_route_parse($path);
if ($route === null) { tb_not_found(); }
if (isset($route['redirect'])) {
    $to = $route['redirect'];
    // 讀一章的譯本參數跟著帶（不合法的由 chapter 頁再處理一次）
    if (str_starts_with($to, '/chapter/') && isset($_GET['v']) && is_string($_GET['v']) && preg_match('/^[A-Z]{2,4}$/D', $_GET['v'])) {
        $to .= '?v=' . $_GET['v'];
    }
    tb_redirect_canonical($to);
}

header('Cache-Control: no-cache');
ob_start();   // 頁面中途出錯時整頁丟掉，只回錯誤頁
try {
    require __DIR__ . '/pages/' . $route['page'] . '.php';
} catch (PDOException $e) {
    // DB 出錯不要把例外訊息給讀者；記 log、回 503（不是 404，避免搜尋引擎當成網址不存在）
    error_log('tbv4 front ' . $route['page'] . ': ' . $e->getMessage());
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code(503);
    header('Retry-After: 60');
    echo '<p>系統忙碌中，請稍後再試。</p>';
}
