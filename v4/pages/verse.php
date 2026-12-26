<?php
// /verse/{卷}/{章}/{節}：單節經文（骨架：列出 v4 有的各中文譯本；英文、分享、每日經文元件在單節經文子票做）
declare(strict_types=1);
/** @var array $route */
$b = $route['book'];
$c = $route['chapter'];
$n = $route['verse'];
$cols = implode(', ', array_map(fn($k) => "`$k`", array_keys(TB_VERSIONS)));   // 白名單欄位
$st = tb_db()->prepare("SELECT $cols FROM chinesebible WHERE Book = ? AND Chapter = ? AND Verse = ?");
$st->execute([$b, $c, $n]);
$row = $st->fetch();
if (!$row) { tb_not_found(); }

$books = tb_books();
$title = $books[$b]['zh'] . ' ' . $c . ':' . $n;
tb_page_start($title, 'bible', tb_guest());
?>
<p class="Crumb"><a href="<?= h(tb_base()) ?>index.php">聖經閱讀</a> / <a href="<?= h(tb_url_chapter($b, $c, null, $n)) ?>"><?= h($books[$b]['zh'] . ' 第 ' . $c . ' 章') ?></a> / <?= h($c . ':' . $n) ?></p>
<h1 class="Title"><?= h($title) ?></h1>
<?php foreach (TB_VERSIONS as $code => $name): $t = trim(strip_tags((string)($row[$code] ?? ''))); if ($t === '') { continue; } ?>
<section class="Card Text">
  <h2 class="Label"><?= h($name) ?></h2>
  <p class="Verse"><?= h($t) ?></p>
</section>
<?php endforeach; ?>
<p><a class="Btn Btn--soft" href="<?= h(tb_url_chapter($b, $c, null, $n)) ?>">讀整章</a></p>
<?php tb_page_end();
