<?php
// /verse/{卷}/{章}/{節}/en：單節英文對照（英文各譯本在前、和合本對照）。
// 對應舊站 /web/bibleenglish/englishVerse.jsp（GA4 #12）；那條轉址在 redirects.tsv 仍是 hold，等 ESV 接好（inc/english.php）才開。
declare(strict_types=1);
require_once __DIR__ . '/../inc/verse_lib.php';
/** @var array $route */
$b = $route['book'];
$c = $route['chapter'];
$n = $route['verse'];
$v = tb_verse_zh($b, $c, $n);
if ($v === null) { tb_not_found(); }
$en = tb_en_verses($b, $c, $n);
if (!$en) { tb_not_found(); }   // 本機英文表都沒有這一節（例：中文分節與英文不同的少數節）

$books = tb_books();
$ref = $books[$b]['zh'] . ' ' . $c . ':' . $n;
$nb = tb_verse_neighbors($b, $c, $n);

tb_page_start($ref . ' 英文聖經', 'bible', tb_guest(), [
    'canonical' => tb_url_verse($b, $c, $n, true),
    'description' => $ref . ' ' . tb_excerpt($en[0]['text'], 120),
]);
?>
<p class="Crumb"><a href="<?= h(tb_url_chapter_index()) ?>">聖經閱讀</a> / <a href="<?= h(tb_url_verse($b, $c, $n)) ?>"><?= h($ref) ?></a> / 英文對照</p>
<h1 class="Title"><?= h($ref) ?> 英文聖經</h1>

<?php if (isset($v['zh']['UNV'])): ?>
<section class="Card Text" lang="zh-Hant">
  <h2 class="Label"><?= h(TB_VERSIONS['UNV']) ?></h2>
  <p class="Verse"><?= h($v['zh']['UNV']) ?></p>
</section>
<?php endif; ?>

<?php foreach ($en as $e): ?>
<section class="Card Text" lang="en">
  <h2 class="Label"><?= h($e['name']) ?> (<?= h($e['code']) ?>)</h2>
  <p class="Verse"><?= h($e['text']) ?></p>
  <?php if ($e['notice'] !== null): ?><p class="Notice"><small><?= h($e['notice']) ?></small></p><?php endif; ?>
</section>
<?php endforeach; ?>

<p><a class="Btn Btn--soft" href="<?= h(tb_url_verse($b, $c, $n)) ?>">中文各譯本</a> <a class="Btn Btn--soft" href="<?= h(tb_url_chapter($b, $c, null, $n)) ?>">讀整章</a></p>

<nav class="Pager" aria-label="前後節">
  <?php if ($nb['prev']): ?><a class="Btn Btn--soft" rel="prev" href="<?= h(tb_url_verse($nb['prev'][0], $nb['prev'][1], $nb['prev'][2], true)) ?>">上一節</a><?php else: ?><span></span><?php endif; ?>
  <?php if ($nb['next']): ?><a class="Btn Btn--soft" rel="next" href="<?= h(tb_url_verse($nb['next'][0], $nb['next'][1], $nb['next'][2], true)) ?>">下一節</a><?php endif; ?>
</nav>
<?php tb_page_end();
