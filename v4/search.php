<?php
// 新版台灣聖經網：經文關鍵字搜尋（和合本，最多 50 筆）
declare(strict_types=1);
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/layout.php';

$q = trim((string)($_GET['q'] ?? ''));
$q = mb_substr($q, 0, 30);
$rows = [];
if ($q !== '') {
    // LIKE 的 % 與 _ 要先跳脫，否則使用者輸入「%」會變成全表比對
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = tb_db()->prepare('SELECT b.Code, b.Chinese, c.Chapter, c.Verse, c.UNV
                              FROM chinesebible c JOIN cniv_book b ON b.Code = c.Book
                             WHERE c.UNV LIKE ? ORDER BY c.ID LIMIT 50');
    $st->execute([$like]);
    $rows = $st->fetchAll();
}
tb_page_start($q === '' ? '搜尋經文' : '搜尋：' . $q, 'bible', tb_guest());
?>
<p class="Crumb"><a href="index.php">聖經閱讀</a> / 搜尋經文</p>
<h1 class="Title">搜尋經文</h1>

<form class="Search" action="search.php" method="get" role="search">
  <label class="Label" for="q">關鍵字</label>
  <div class="Search-row">
    <div class="Search-box"><?= tb_icon('search') ?><input id="q" name="q" type="search" value="<?= h($q) ?>" maxlength="30" required></div>
    <button class="Btn" type="submit">搜尋聖經</button>
  </div>
</form>

<?php if ($q !== ''): ?>
  <p class="Lead" role="status"><?= $rows ? '和合本中找到 ' . count($rows) . (count($rows) === 50 ? '+' : '') . ' 節' : '和合本中沒有找到「' . h($q) . '」' ?></p>
  <ol class="Results">
    <?php foreach ($rows as $r):
      $text = h((string)$r['UNV']);
      $mark = str_replace(h($q), '<mark>' . h($q) . '</mark>', $text); ?>
      <li class="Card"><a href="read.php?b=<?= h($r['Code']) ?>&amp;c=<?= (int)$r['Chapter'] ?>#v<?= (int)$r['Verse'] ?>"><?= h($r['Chinese']) ?> <?= (int)$r['Chapter'] ?>:<?= (int)$r['Verse'] ?></a>
        <p><?= $mark ?></p></li>
    <?php endforeach; ?>
  </ol>
<?php endif; ?>
<?php tb_page_end();
