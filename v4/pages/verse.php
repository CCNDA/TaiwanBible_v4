<?php
// /verse/{卷}/{章}/{節}：單節經文正式版——中文各譯本在前、英文（本機公版，來源可替換：inc/english.php）在後。
// 對應舊站 /web/bibleenglish/chineseVerse.jsp（GA4 #1）。經節不存在回 404。
declare(strict_types=1);
require_once __DIR__ . '/../inc/verse_lib.php';
/** @var array $route */
$b = $route['book'];
$c = $route['chapter'];
$n = $route['verse'];
$v = tb_verse_zh($b, $c, $n);
if ($v === null) { tb_not_found(); }

$books = tb_books();
$ref = $books[$b]['zh'] . ' ' . $c . ':' . $n;
$en = tb_en_verses($b, $c, $n);
$nb = tb_verse_neighbors($b, $c, $n);
$first = $v['zh']['UNV'] ?? (reset($v['zh']) ?: '');

tb_page_start($ref, 'bible', tb_guest(), [
    'canonical' => tb_url_verse($b, $c, $n),
    'description' => $ref . ' ' . tb_excerpt($first),
]);
?>
<p class="Crumb"><a href="<?= h(tb_url_chapter_index()) ?>">聖經閱讀</a> / <a href="<?= h(tb_url_chapter($b, $c, null, $n)) ?>"><?= h($books[$b]['zh'] . ' 第 ' . $c . ' 章') ?></a> / <?= h($c . ':' . $n) ?></p>
<h1 class="Title"><?= h($ref) ?></h1>

<?php foreach ($v['zh'] as $code => $t): ?>
<section class="Card Text" lang="zh-Hant">
  <h2 class="Label"><?= h(TB_VERSIONS[$code]) ?></h2>
  <p class="Verse"><?= h($t) ?></p>
</section>
<?php endforeach; ?>

<?php if ($en): ?>
<h2 class="Title Title--sub" id="english">English</h2>
<?php foreach ($en as $e): ?>
<section class="Card Text" lang="en">
  <h3 class="Label"><?= h($e['name']) ?> (<?= h($e['code']) ?>)</h3>
  <p class="Verse"><?= h($e['text']) ?></p>
  <?php if ($e['notice'] !== null): ?><p class="Notice"><small><?= h($e['notice']) ?></small></p><?php endif; ?>
</section>
<?php endforeach; endif; ?>

<p><a class="Btn Btn--soft" href="<?= h(tb_url_chapter($b, $c, null, $n)) ?>">讀整章</a> <?php if ($en): ?><a class="Btn Btn--soft" href="<?= h(tb_url_verse($b, $c, $n, true)) ?>">英文對照</a><?php endif; ?></p>

<nav class="Pager" aria-label="前後節">
  <?php if ($nb['prev']): ?><a class="Btn Btn--soft" rel="prev" href="<?= h(tb_url_verse(...$nb['prev'])) ?>">上一節</a><?php else: ?><span></span><?php endif; ?>
  <?php if ($nb['next']): ?><a class="Btn Btn--soft" rel="next" href="<?= h(tb_url_verse(...$nb['next'])) ?>">下一節</a><?php endif; ?>
</nav>
<?php tb_page_end();
