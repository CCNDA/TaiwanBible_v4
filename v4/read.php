<?php
// 新版台灣聖經網：讀經頁（真資料，jackpu_main.chinesebible）
declare(strict_types=1);
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/layout.php';

$books = tb_books();
$b = strtoupper((string)($_GET['b'] ?? 'JHN'));
if (!isset($books[$b])) { $b = 'JHN'; }
$max = $books[$b]['max'];
$c = filter_var($_GET['c'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]) ?: 1;
$v = tb_version($_GET['v'] ?? null);

// 欄位名來自白名單 TB_VERSIONS，其餘全部走參數
$st = tb_db()->prepare("SELECT Verse, `$v` AS T FROM chinesebible WHERE Book = ? AND Chapter = ? ORDER BY Verse");
$st->execute([$b, $c]);
$verses = $st->fetchAll();

$title = $books[$b]['zh'] . ' 第 ' . $c . ' 章';
$url = fn(string $bk, int $ch) => 'read.php?b=' . rawurlencode($bk) . '&c=' . $ch . '&v=' . rawurlencode($v);
tb_page_start($title, 'bible', tb_guest());
?>
<p class="Crumb"><a href="index.php">聖經閱讀</a> / <?= h($title) ?></p>
<h1 class="Title"><?= h($title) ?></h1>

<form class="Ver" action="read.php" method="get">
  <input type="hidden" name="b" value="<?= h($b) ?>"><input type="hidden" name="c" value="<?= $c ?>">
  <label class="Label" for="ver">聖經版本</label>
  <select id="ver" name="v" data-autosubmit><?php foreach (TB_VERSIONS as $code => $name): ?>
    <option value="<?= h($code) ?>"<?= $code === $v ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
  </select>
  <noscript><button class="Btn Btn--small" type="submit">切換</button></noscript>
</form>

<article class="Card Text" data-last-read="<?= h(json_encode(['b' => $b, 'c' => $c, 'v' => $v, 'label' => $title . '・' . TB_VERSIONS[$v]], JSON_UNESCAPED_UNICODE)) ?>">
  <?php if (!$verses || trim(implode('', array_column($verses, 'T'))) === ''): ?>
    <p>這個譯本目前沒有本章經文，請換一個版本。</p>
  <?php else: foreach ($verses as $r): ?>
    <p class="Verse" id="v<?= (int)$r['Verse'] ?>"><sup><?= (int)$r['Verse'] ?></sup><?= h(strip_tags((string)$r['T'])) ?></p>
  <?php endforeach; endif; ?>
</article>

<nav class="Pager" aria-label="章節">
  <?php if ($c > 1): ?><a class="Btn Btn--soft" href="<?= h($url($b, $c - 1)) ?>">上一章</a><?php else: ?><span></span><?php endif; ?>
  <?php if ($c < $max): ?><a class="Btn Btn--soft" href="<?= h($url($b, $c + 1)) ?>">下一章</a><?php endif; ?>
</nav>
<?php tb_page_end();
