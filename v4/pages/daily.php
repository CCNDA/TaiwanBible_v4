<?php
// /daily/（今天）與 /daily/YYYY-MM-DD：每日經文（骨架）。
// 舊站 DailyVerse 只用月日（Date＝MMDD）查，年份不影響；台灣時間。
// DB 帳號要有 jackpu_main.dailyverse 的 SELECT（bruno-lab 12/26 已加；正式主機準備時一起加）。
declare(strict_types=1);
/** @var array $route */
$tz = new DateTimeZone('Asia/Taipei');
$date = $route['date'] ?? (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$mmdd = substr($date, 5, 2) . substr($date, 8, 2);

$row = null;
try {
    $st = tb_db()->prepare('SELECT c.Book, c.Chapter, c.Verse, c.UNV FROM dailyverse d JOIN chinesebible c ON c.ID = d.BibleID WHERE d.Date = ? LIMIT 1');
    $st->execute([$mmdd]);
    $row = $st->fetch() ?: null;
} catch (PDOException $e) {
    error_log('tbv4 daily: ' . $e->getMessage());
}
if ($row === null) { tb_not_found(); }

$books = tb_books();
$ref = $books[$row['Book']]['zh'] . ' ' . (int)$row['Chapter'] . ':' . (int)$row['Verse'];
$title = '每日經文 ' . $date;
tb_page_start($title, 'bible', tb_guest());
?>
<p class="Crumb"><a href="<?= h(tb_base()) ?>index.php">聖經閱讀</a> / 每日經文</p>
<h1 class="Title"><?= h($title) ?></h1>
<article class="Card Text">
  <p class="Verse"><?= h(trim(strip_tags((string)$row['UNV']))) ?></p>
  <p><a href="<?= h(tb_url_verse($row['Book'], (int)$row['Chapter'], (int)$row['Verse'])) ?>"><?= h($ref) ?></a></p>
</article>
<?php tb_page_end();
