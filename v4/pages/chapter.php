<?php
// /chapter/{卷}/{章}[?v=譯本]：讀一章（骨架，內容同 read.php，連結改新目錄）
declare(strict_types=1);
/** @var array $route */
$b = $route['book'];
$c = $route['chapter'];
$books = tb_books();
$max = $books[$b]['max'];
$v = tb_version(isset($_GET['v']) ? (string)$_GET['v'] : null);

// 欄位名來自白名單 TB_VERSIONS，其餘全部走參數
$st = tb_db()->prepare("SELECT Verse, `$v` AS T FROM chinesebible WHERE Book = ? AND Chapter = ? ORDER BY Verse");
$st->execute([$b, $c]);
$verses = $st->fetchAll();

$title = $books[$b]['zh'] . ' 第 ' . $c . ' 章';
tb_page_start($title, 'bible', tb_guest());
?>
<p class="Crumb"><a href="<?= h(tb_base()) ?>index.php">聖經閱讀</a> / <?= h($title) ?></p>
<h1 class="Title"><?= h($title) ?></h1>

<form class="Ver" action="<?= h(tb_url_chapter($b, $c)) ?>" method="get">
  <label class="Label" for="ver">聖經版本</label>
  <select id="ver" name="v" data-autosubmit><?php foreach (TB_VERSIONS as $code => $name): ?>
    <option value="<?= h($code) ?>"<?= $code === $v ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
  </select>
  <noscript><button class="Btn Btn--small" type="submit">切換</button></noscript>
</form>

<article class="Card Text">
  <?php if (!$verses || trim(implode('', array_column($verses, 'T'))) === ''): ?>
    <p>這個譯本目前沒有本章經文，請換一個版本。</p>
  <?php else: foreach ($verses as $r): ?>
    <p class="Verse" id="v<?= (int)$r['Verse'] ?>"><sup><a href="<?= h(tb_url_verse($b, $c, (int)$r['Verse'])) ?>"><?= (int)$r['Verse'] ?></a></sup><?= h(strip_tags((string)$r['T'])) ?></p>
  <?php endforeach; endif; ?>
</article>

<nav class="Pager" aria-label="章節">
  <?php if ($c > 1): ?><a class="Btn Btn--soft" href="<?= h(tb_url_chapter($b, $c - 1, $v)) ?>">上一章</a><?php else: ?><span></span><?php endif; ?>
  <?php if ($c < $max): ?><a class="Btn Btn--soft" href="<?= h(tb_url_chapter($b, $c + 1, $v)) ?>">下一章</a><?php endif; ?>
</nav>
<?php tb_page_end();
