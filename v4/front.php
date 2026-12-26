<?php
// 新目錄前端控制器：nginx 把 /chapter/、/verse/、/daily/ 交到這裡（deploy/nginx/），依路徑分派到 pages/。
// 目前是 A 波骨架：每頁都是最小可用版，正式版面（GA4、canonical、noindex 依主機）在共用基礎另做。
declare(strict_types=1);
define('TB_BASE', '/v4/');
require __DIR__ . '/inc/routes.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/layout.php';

function tb_not_found(): never {
    http_response_code(404);
    tb_page_start('找不到這一頁', '', tb_guest()); ?>
<h1 class="Title">找不到這一頁</h1>
<p>網址可能打錯了，或這一頁已經移動。</p>
<p><a class="Btn Btn--soft" href="<?= h(tb_base()) ?>index.php">回聖經閱讀</a></p>
<?php tb_page_end();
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

header('Cache-Control: no-cache');
require __DIR__ . '/pages/' . $route['page'] . '.php';
