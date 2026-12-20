<?php
// 新版台灣聖經網：個人儀表板（登入後首頁，Figma 5-1）
// 第一版（12/18）只有版面＋示意資料；12/22 接會員、靈修筆記、點數的真資料。
declare(strict_types=1);
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/layout.php';

$u = tb_demo_user();
$demo = [
    'streak' => 5, 'todayDone' => true,
    'questions' => ['total' => 12, 'answered' => 8, 'waiting' => 4],
    'answers' => ['helped' => 23, 'week' => 5],
    'notes' => [
        ['ref' => '哥林多後書 10:3-4', 'text' => '因為我們雖然在血氣中行事，卻不憑著血氣爭戰。我們爭戰的兵器本不是屬血氣的……', 'views' => 128, 'likes' => 24, 'comments' => 8],
        ['ref' => '詩篇 23:1', 'text' => '耶和華是我的牧者，我必不致缺乏。今天重讀這句，想起這一週被照顧的每個細節……', 'views' => 89, 'likes' => 31, 'comments' => 12],
    ],
    'points' => ['now' => 1250, 'week' => 50],
];
tb_page_start('個人儀表板', 'dash', $u);
?>
<p class="Notice" role="note"><strong>新版預覽：</strong>本頁的數字與筆記都是示意資料，還沒有連到你的會員帳號（預計 12/22 接上）。</p>

<section class="Banner Banner--gold" aria-labelledby="b1">
  <div><h2 id="b1">設定個人介紹</h2><p>完成可獲得 50 點禮券</p></div>
  <a class="Btn Btn--coral" href="#" aria-disabled="true">立即設定</a>
</section>

<div class="Grid">
  <section class="Card Stat" aria-labelledby="s1">
    <h2 class="Card-h" id="s1">靈修筆記</h2>
    <p class="Muted">今日尚未撰寫</p>
    <div class="Stack"><a class="Btn Btn--block" href="#" aria-disabled="true">撰寫筆記</a><a class="Btn Btn--ghost Btn--block" href="#" aria-disabled="true">查看全部</a></div>
  </section>
  <section class="Card Stat" aria-labelledby="s2">
    <h2 class="Card-h" id="s2">靈修現況</h2>
    <p class="Big"><?= $demo['streak'] ?></p><p class="Muted">連續天數</p>
    <p class="Ok"><?= $demo['todayDone'] ? '已完成' : '未完成' ?></p><p class="Muted">今日進度</p>
  </section>
  <section class="Card Stat" aria-labelledby="s3">
    <h2 class="Card-h" id="s3">我的問題</h2>
    <dl class="Kv">
      <div><dt>總計問題</dt><dd><?= $demo['questions']['total'] ?></dd></div>
      <div class="Ok"><dt>已回覆</dt><dd><?= $demo['questions']['answered'] ?></dd></div>
      <div class="Warn"><dt>待回覆</dt><dd><?= $demo['questions']['waiting'] ?></dd></div>
    </dl>
    <a class="Btn Btn--ghost Btn--block" href="#" aria-disabled="true">查看詳情</a>
  </section>
  <section class="Card Stat" aria-labelledby="s4">
    <h2 class="Card-h" id="s4">我的回答</h2>
    <p class="Big"><?= $demo['answers']['helped'] ?></p><p class="Muted">幫助他人</p>
    <p class="Ok"><?= $demo['answers']['week'] ?></p><p class="Muted">本週回答</p>
    <a class="Btn Btn--ghost Btn--block" href="#" aria-disabled="true">管理回答</a>
  </section>
</div>

<section class="Card" aria-labelledby="n1">
  <h2 class="Card-h" id="n1">最近靈修筆記</h2>
  <div class="Notes">
    <?php foreach ($demo['notes'] as $n): ?>
      <article class="Note">
        <h3><?= h($n['ref']) ?></h3>
        <p><?= h($n['text']) ?></p>
        <p class="Meta"><span>瀏覽 <?= $n['views'] ?></span><span>讚 <?= $n['likes'] ?></span><span>留言 <?= $n['comments'] ?></span></p>
      </article>
    <?php endforeach; ?>
  </div>
</section>

<section class="Card" aria-labelledby="p1">
  <h2 class="Card-h" id="p1">點數總覽</h2>
  <div class="Points">
    <div><p class="Big"><?= number_format($demo['points']['now']) ?></p><p class="Muted">目前點數</p></div>
    <div class="Right"><p class="Ok">+<?= $demo['points']['week'] ?></p><p class="Muted">本週獲得</p></div>
  </div>
  <div class="Row2"><a class="Btn Btn--ghost Btn--block" href="#" aria-disabled="true">使用記錄</a><a class="Btn Btn--block" href="#" aria-disabled="true">賺取點數</a></div>
</section>

<section class="Banner Banner--coral" aria-labelledby="b2">
  <div><h2 id="b2">聖經書籤通過通知</h2><p>超過七天未領取的禮物將無法再領取，請盡速領取。</p></div>
  <a class="Btn Btn--white" href="#" aria-disabled="true">立即領取</a>
</section>
<?php tb_page_end();
