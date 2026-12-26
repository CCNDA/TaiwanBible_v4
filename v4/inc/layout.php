<?php
// 新版台灣聖經網：共用頁首、左選單、手機版抽屜
// 兩種模式：
//   /v4/*.php（beta 預覽頁）：行為不變——永遠 noindex、沒有 GA4、資源走相對路徑 assets/、選單是 Figma 預覽版
//   新目錄頁（front.php 先 define('TB_FRONT', true)）：正式版——noindex／GA4 依環境（inc/config.php）、canonical、
//     資源走 /assets/（網址不含 v4）、選單是 A 波內容＋連回舊站
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

const TB_VERSION_LABEL = 'v4.0.0-preview.1';
/** 新目錄頁頁尾顯示的版本（A 波） */
const TB_FRONT_VERSION_LABEL = 'v4.0.0-a.2';

function tb_is_front(): bool {
    return defined('TB_FRONT') && TB_FRONT === true;
}

/** 舊頁（/v4/*.php）用相對路徑＝''；舊寫法 define('TB_BASE', '/v4/') 仍支援 */
function tb_base(): string {
    return defined('TB_BASE') ? TB_BASE : '';
}

/** 靜態資源網址：新目錄頁走 /assets/，/v4/ 頁沿用原本的相對路徑 */
function tb_asset(string $file): string {
    return (tb_is_front() ? '/assets/' : tb_base() . 'assets/') . $file;
}

/** 左選單項目：[key, 文字, 網址(null=尚未做), 圖示]；/v4/ 頁的網址是相對路徑，新目錄頁是站內絕對路徑 */
function tb_nav_items(): array {
    if (tb_is_front()) {
        // A 波：v4 已有的兩組在前；其餘照計畫「連回舊站」，各波上線後再換成新目錄
        return [
            ['bible',  '聖經閱讀', '/chapter/', 'book'],
            ['daily',  '每日經文', '/daily/', 'open-book'],
            ['lyrics', '詩歌',     '/web/lyrics/index.jsp', 'heart'],
            ['wiki',   '聖經百科', '/web/wiki/first.jsp', 'bulb'],
            ['blog',   '部落格',   '/web/main/blog.jsp', 'people'],
            ['news',   '新聞',     '/web/news/first.jsp', 'bookmark'],
            ['member', '會員功能', '/web/first.jsp', 'gear'],
        ];
    }
    return [
        ['dash',   '個人儀表板', 'dashboard.php', 'home'],
        ['social', '社群動態牆', null, 'people'],
        ['bible',  '聖經閱讀',   'index.php', 'book'],
        ['devo',   '每日靈修',   null, 'open-book'],
        ['wiki',   '知識庫',     null, 'bulb'],
        ['give',   '奉獻',       null, 'heart'],
        ['fav',    '我的收藏',   null, 'bookmark'],
        ['set',    '帳號設定',   null, 'gear'],
    ];
}

function tb_icon(string $name): string {
    // 線條圖示（currentColor），純裝飾，旁邊一定有文字，所以 aria-hidden
    $p = [
        'home'      => '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'people'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.5-4 3.2-6 6.5-6s6 2 6.5 6"/><circle cx="17" cy="9" r="2.5"/><path d="M16 14c3 0 5 1.8 5.5 5"/>',
        'book'      => '<path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h11"/><path d="M11 7v5M8.5 9.5h5"/>',
        'open-book' => '<path d="M3 5h6a3 3 0 0 1 3 3v12a2 2 0 0 0-2-2H3z"/><path d="M21 5h-6a3 3 0 0 0-3 3v12a2 2 0 0 1 2-2h7z"/>',
        'bulb'      => '<path d="M9 18h6M10 21h4"/><path d="M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2.1h5c0-.9.4-1.6 1-2.1A6 6 0 0 0 12 3z"/>',
        'heart'     => '<path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z"/>',
        'bookmark'  => '<path d="M6 3h12v18l-6-4-6 4z"/>',
        'gear'      => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'close'     => '<path d="M6 6l12 12M18 6L6 18"/>',
        'search'    => '<circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/>',
        'bell'      => '<path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . ($p[$name] ?? '') . '</svg>';
}

/** 左選單本體；桌機側欄與手機抽屜共用同一份輸出 */
function tb_nav(string $current, array $user): string {
    ob_start(); ?>
    <div class="Nav-profile">
      <?php if ($user['logged']): ?>
        <img class="Nav-avatar" src="<?= h($user['avatar']) ?>" alt="" width="72" height="72">
        <p class="Nav-name"><?= h($user['name']) ?></p>
        <?php if (isset($user['points'])): ?><p class="Nav-points"><?= tb_icon('book') ?><?= h(number_format($user['points'])) ?> 點</p><?php endif; ?>
        <?php if (!empty($user['csrf'])): ?><?= tb_logout_form('Btn Btn--outline') ?><?php endif; ?>
      <?php else: ?>
        <p class="Nav-greet">平安，歡迎來到台灣聖經網</p>
        <p class="Nav-sub">每日與神同行</p>
        <a class="Btn Btn--outline" href="<?= h(tb_login_href()) ?>">登入／註冊</a>
      <?php endif; ?>
    </div>
    <ul class="Nav-list">
      <?php foreach (tb_nav_items() as [$key, $label, $href, $icon]): ?>
        <li>
          <?php if ($href === null): ?>
            <span class="Nav-item is-soon"><?= tb_icon($icon) ?><?= h($label) ?><small>即將推出</small></span>
          <?php else: ?>
            <a class="Nav-item" href="<?= h(tb_is_front() ? $href : tb_base() . $href) ?>"<?= $key === $current ? ' aria-current="page"' : '' ?>><?= tb_icon($icon) ?><?= h($label) ?></a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <div class="Nav-foot">
      <p><a href="https://www.taiwanbible.com/web/about/privacy.jsp">隱私政策</a>｜<a href="https://www.taiwanbible.com/web/about/terms.jsp">服務條款</a></p>
      <p>網站服務由 中華基督教網路發展協會 提供</p>
      <p class="Nav-ver"><?= tb_is_front() ? '網站版本 ' . TB_FRONT_VERSION_LABEL : '新版預覽 ' . TB_VERSION_LABEL ?></p>
    </div>
    <?php return ob_get_clean();
}

/**
 * <head> 裡依環境而定的部分（抽出來方便單元測試）。
 * $meta：canonical＝站內路徑（例 /verse/JHN/3/16）、description、noindex＝true 表示這頁本身不收錄（例 404）
 */
function tb_head_meta(array $meta, ?array $server = null): string {
    $out = '';
    if (!tb_is_front()) {
        return '<meta name="robots" content="noindex">' . "\n";   // /v4/ 預覽頁：永遠 noindex，沒有 GA4、沒有 canonical（原行為）
    }
    $prod = tb_is_prod($server);
    if (!$prod || !empty($meta['noindex'])) {
        $out .= '<meta name="robots" content="noindex">' . "\n";
    }
    if (!empty($meta['description'])) {
        $out .= '<meta name="description" content="' . h($meta['description']) . '">' . "\n";
    }
    if (!empty($meta['canonical']) && empty($meta['noindex'])) {
        $out .= '<link rel="canonical" href="' . h(tb_canonical_url($meta['canonical'])) . '">' . "\n";
    }
    if ($prod) {
        $id = TB_GA4_ID;
        $out .= '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $id . '"></script>' . "\n"
              . "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . $id . "');</script>\n";
    }
    return $out;
}

function tb_page_start(string $title, string $current, array $user, array $meta = []): void {
    $suffix = tb_is_front() ? '｜台灣聖經網' : '｜台灣聖經網（新版預覽）';
    $home = tb_is_front() ? '/chapter/' : tb_base() . 'index.php'; ?>
<!DOCTYPE html>
<html lang="zh-Hant-TW">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= tb_head_meta($meta) ?>
<title><?= h($title) ?><?= h($suffix) ?></title>
<link rel="stylesheet" href="<?= h(tb_asset('app.css')) ?>?v=5">
<script src="<?= h(tb_asset('app.js')) ?>?v=2" defer></script>
</head>
<body>
<a class="Skip" href="#main">跳到主要內容</a>

<dialog class="Drawer" id="drawer" aria-label="網站選單">
  <div class="Drawer-scroller">
    <nav class="Drawer-sheet Nav" aria-label="主選單">
      <button type="button" class="IconBtn Drawer-close" id="drawer-close" aria-label="關閉選單" autofocus><?= tb_icon('close') ?></button>
      <?= tb_nav($current, $user) ?>
    </nav>
  </div>
</dialog>

<div class="Shell">
  <header class="Top">
    <button type="button" class="IconBtn Top-menu" id="drawer-open" aria-label="選單" aria-expanded="false" aria-controls="drawer"><?= tb_icon('menu') ?></button>
    <a class="Top-logo" href="<?= h($home) ?>"><img src="<?= h(tb_asset('logo_small.jpg')) ?>" alt="" width="40" height="40"><span>台灣聖經網<small>TAIWAN BIBLE</small></span></a>
    <div class="Top-actions">
      <?php if ($user['logged']): ?>
        <?php if (!tb_is_front()): ?><a class="IconBtn" href="<?= h(tb_base()) ?>dashboard.php" aria-label="通知（示意）"><?= tb_icon('bell') ?></a><?php endif; ?>
        <img class="Top-avatar" src="<?= h($user['avatar']) ?>" alt="<?= h($user['name']) ?>" width="36" height="36">
        <?php if (!empty($user['csrf'])): ?><?= tb_logout_form('Btn Btn--small') ?><?php endif; ?>
      <?php else: ?>
        <a class="Btn Btn--small" href="<?= h(tb_login_href()) ?>">登入</a>
      <?php endif; ?>
    </div>
  </header>
  <nav class="Side Nav" aria-label="主選單"><?= tb_nav($current, $user) ?></nav>
  <main class="Main" id="main">
<?php }

function tb_page_end(): void { ?>
  </main>
</div>
</body>
</html>
<?php }

/** 「登入」連結：新目錄頁走 v4 登入（舊站登入後帶簽章回到這一頁，inc/auth.php）；/v4/ 預覽頁照舊連舊站登入頁 */
function tb_login_href(): string {
    return tb_is_front() ? tb_login_url() : '/web/login.jsp';
}

/** 登出按鈕（POST＋CSRF token；/auth/logout 會一併登出舊站） */
function tb_logout_form(string $class): string {
    $u = tb_user();
    if (empty($u['csrf'])) { return ''; }
    return '<form class="Logout" method="post" action="/auth/logout"><input type="hidden" name="csrf" value="' . h($u['csrf'])
         . '"><button type="submit" class="' . h($class) . '">登出</button></form>';
}

/** /v4/ 預覽頁：一律訪客（新目錄頁改用 inc/auth.php 的 tb_user()）；儀表板用示意會員 */
function tb_guest(): array {
    return ['logged' => false];
}
function tb_demo_user(): array {
    return ['logged' => true, 'name' => '示意會員', 'points' => 1250,
            'avatar' => tb_base() . 'assets/avatar-demo.svg'];
}
