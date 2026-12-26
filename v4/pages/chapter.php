<?php
// /chapter/{卷}/{章}[?v=譯本]：讀一章（正式版）。超出章數、卷不存在在路由就回 404（不會靜默回第 1 章）。
// 對應舊站 /web/bible/readChapter.jsp、/m/bible/readChapter.jsp。
declare(strict_types=1);
/** @var array $route */
$b = $route['book'];
$c = $route['chapter'];
$books = tb_books();
$max = $books[$b]['max'];

// 譯本：只收白名單；帶了 UNV（預設）或不認得的值 → 301 到不帶 ?v 的正規網址，避免重複內容
$v = 'UNV';
if (isset($_GET['v'])) {
    $raw = is_string($_GET['v']) ? $_GET['v'] : '';
    if ($raw === 'UNV' || !isset(TB_VERSIONS[$raw])) { tb_redirect_canonical(tb_url_chapter($b, $c)); }
    $v = $raw;
}

// 欄位名來自白名單 TB_VERSIONS，其餘全部走參數
$st = tb_db()->prepare("SELECT Verse, `$v` AS T FROM chinesebible WHERE Book = ? AND Chapter = ? ORDER BY Verse");
$st->execute([$b, $c]);
$verses = $st->fetchAll();
if (!$verses) { tb_not_found(); }
$empty = trim(implode('', array_map(fn($r) => strip_tags((string)$r['T']), $verses))) === '';

$title = $books[$b]['zh'] . ' 第 ' . $c . ' 章';
tb_page_start($title . ($v !== 'UNV' ? '（' . TB_VERSIONS[$v] . '）' : ''), 'bible', tb_guest(), [
    'canonical' => tb_url_chapter($b, $c, $v),
    'description' => $title . ' ' . TB_VERSIONS[$v] . ($empty ? '' : ' ' . mb_substr(trim(strip_tags((string)$verses[0]['T'])), 0, 60)),
    'noindex' => $empty,   // 這個譯本沒有本章（例：新譯本缺卷）就不收錄
]);
?>
<p class="Crumb"><a href="<?= h(tb_url_chapter_index()) ?>">聖經閱讀</a> / <?= h($title) ?></p>
<h1 class="Title"><?= h($title) ?></h1>

<form class="Ver" action="<?= h(tb_url_chapter($b, $c)) ?>" method="get">
  <label class="Label" for="ver">聖經版本</label>
  <select id="ver" name="v" data-autosubmit><?php foreach (TB_VERSIONS as $code => $name): ?>
    <option value="<?= h($code) ?>"<?= $code === $v ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
  </select>
  <noscript><button class="Btn Btn--small" type="submit">切換</button></noscript>
</form>

<article class="Card Text" data-last-read="<?= h(json_encode(['b' => $b, 'c' => $c, 'v' => $v, 'label' => $title . '・' . TB_VERSIONS[$v]], JSON_UNESCAPED_UNICODE)) ?>">
  <?php if ($empty): ?>
    <p>這個譯本目前沒有本章經文，請換一個版本。</p>
  <?php else: foreach ($verses as $r): ?>
    <p class="Verse" id="v<?= (int)$r['Verse'] ?>"><sup><a href="<?= h(tb_url_verse($b, $c, (int)$r['Verse'])) ?>"><?= (int)$r['Verse'] ?></a></sup><?= h(strip_tags((string)$r['T'])) ?></p>
  <?php endforeach; endif; ?>
</article>

<nav class="Pager" aria-label="章節">
  <?php if ($c > 1): ?><a class="Btn Btn--soft" rel="prev" href="<?= h(tb_url_chapter($b, $c - 1, $v)) ?>">上一章</a><?php else: ?><span></span><?php endif; ?>
  <?php if ($c < $max): ?><a class="Btn Btn--soft" rel="next" href="<?= h(tb_url_chapter($b, $c + 1, $v)) ?>">下一章</a><?php endif; ?>
</nav>
<?php tb_page_end();
