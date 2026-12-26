<?php
// /daily/（今天）與 /daily/YYYY-MM-DD：每日經文正式版。對應舊站 /web/bible/dailyverse.jsp、/m/bible/dailyverse.jsp。
// 舊站：DailyVerse.Date＝MMDD（只看月日，年份不影響），顯示 DailyVerse.Bible 那段文字（48/366 天與和合本整節不同，是編選過的），台灣時間。
// 前一天／後一天照舊站。年份只收 2000～2099（routes.php），避免無限多個網址被爬。
// DB 帳號要有 jackpu_main.dailyverse 的 SELECT（bruno-lab 12/26 已加；正式主機準備時一起加）。
declare(strict_types=1);
require_once __DIR__ . '/../inc/verse_lib.php';
/** @var array $route */
$tz = new DateTimeZone('Asia/Taipei');
$isToday = $route['date'] === null;
$date = $route['date'] ?? (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$mmdd = substr($date, 5, 2) . substr($date, 8, 2);

$st = tb_db()->prepare('SELECT d.Bible, c.Book, c.Chapter, c.Verse, c.UNV FROM dailyverse d JOIN chinesebible c ON c.ID = d.BibleID WHERE d.Date = ? ORDER BY d.ID LIMIT 1');
$st->execute([$mmdd]);
$row = $st->fetch() ?: null;
if ($row === null) { tb_not_found(); }

$b = $row['Book'];
$c = (int)$row['Chapter'];
$n = (int)$row['Verse'];
$text = trim(strip_tags((string)$row['Bible']));
if ($text === '') { $text = trim(strip_tags((string)$row['UNV'])); }
$books = tb_books();
$ref = $books[$b]['zh'] . ' ' . $c . ':' . $n;
$en = tb_en_verses($b, $c, $n, ['ESV', 'KJV']);   // 英文只放一個（ESV 接好後自動優先，否則 KJV）
$en = $en ? [$en[0]] : [];

$d = new DateTimeImmutable($date, $tz);
$prev = $d->modify('-1 day')->format('Y-m-d');
$next = $d->modify('+1 day')->format('Y-m-d');
$label = (int)$d->format('n') . ' 月 ' . (int)$d->format('j') . ' 日';
$title = $isToday ? '今日經文' : '每日經文 ' . $date;

if ($isToday) { header('Cache-Control: no-cache, max-age=0'); }
tb_page_start($title, 'daily', tb_guest(), [
    // /daily/ 的內容每天換，canonical 指自己；日期頁指自己
    'canonical' => tb_url_daily($isToday ? null : $date),
    'description' => $label . ' 每日經文：' . $ref . ' ' . tb_excerpt($text),
]);
?>
<p class="Crumb"><a href="<?= h(tb_url_chapter_index()) ?>">聖經閱讀</a> / 每日經文</p>
<h1 class="Title"><?= h($title) ?></h1>
<p class="Lead"><?= h($date) ?>（<?= h($label) ?>）</p>
<article class="Card Text">
  <p class="Verse" lang="zh-Hant"><?= h($text) ?></p>
  <p><a href="<?= h(tb_url_verse($b, $c, $n)) ?>"><?= h($ref) ?></a></p>
  <?php foreach ($en as $e): ?>
  <p class="Verse" lang="en"><?= h($e['text']) ?> <small>(<?= h($e['code']) ?>)</small></p>
  <?php if ($e['notice'] !== null): ?><p class="Notice"><small><?= h($e['notice']) ?></small></p><?php endif; ?>
  <?php endforeach; ?>
</article>
<p><a class="Btn Btn--soft" href="<?= h(tb_url_chapter($b, $c, null, $n)) ?>">讀整章</a> <a class="Btn Btn--soft" href="<?= h(tb_url_verse($b, $c, $n)) ?>">各譯本對照</a></p>
<nav class="Daily-nav" aria-label="日期">
  <?php if (tb_route_date_ok($prev)): ?><a class="Btn Btn--soft" href="<?= h(tb_url_daily($prev)) ?>">前一天</a><?php else: ?><span></span><?php endif; ?>
  <?php if (!$isToday): ?><a class="Btn Btn--soft" href="<?= h(tb_url_daily()) ?>">今天</a><?php endif; ?>
  <?php if (tb_route_date_ok($next)): ?><a class="Btn Btn--soft" href="<?= h(tb_url_daily($next)) ?>">後一天</a><?php endif; ?>
</nav>
<?php tb_page_end();
