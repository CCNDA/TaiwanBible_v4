<?php
// /chapter/：聖經閱讀入口（選經卷）。內容同 /v4/index.php，連結改新目錄；搜尋在 v4 搜尋上線前送舊站 /web/bible/search.jsp。
declare(strict_types=1);
// 下方「開始閱讀」表單送出（?b=&c=&v=）→ 301 到那一章；參數不合法就照常顯示入口頁
if (isset($_GET['b'], $_GET['c']) && is_string($_GET['b']) && is_string($_GET['c'])) {
    $pb = tb_route_book($_GET['b']);
    $pc = tb_route_num($_GET['c']);
    if ($pb !== null && $pc !== null && tb_book_chapter_ok($pb, $pc)) {
        $pv = (isset($_GET['v']) && is_string($_GET['v']) && isset(TB_VERSIONS[$_GET['v']])) ? $_GET['v'] : null;
        tb_redirect_canonical(tb_url_chapter($pb, $pc, $pv));
    }
}
$books = tb_books();
$ot = array_filter($books, fn($b) => $b['id'] <= 39);
$nt = array_filter($books, fn($b) => $b['id'] >= 40);
// 給前端「經卷→章數」連動用；只有代碼、名稱、章數，沒有任何私人資料
$bookJson = json_encode(array_map(fn($c, $b) => [$c, $b['zh'], $b['max']], array_keys($books), $books),
                        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

tb_page_start('聖經閱讀', 'bible', tb_guest(), [
    'canonical' => tb_url_chapter_index(),
    'description' => '線上閱讀聖經：和合本、新譯本、呂振中譯本、新普及譯本、當代譯本，舊約 39 卷、新約 27 卷。',
]);
?>
<p class="Crumb">聖經閱讀 / 讓神的話，陪伴每一天</p>
<h1 class="Title">讓神的話，陪伴每一天</h1>
<p class="Lead">選擇經卷與章節，開始今天的閱讀。</p>

<form class="Search" action="/web/bible/search.jsp" method="get" role="search">
  <label class="Label" for="q">搜尋經文</label>
  <div class="Search-row">
    <div class="Search-box">
      <?= tb_icon('search') ?>
      <input id="q" name="keyword" type="search" placeholder="輸入關鍵字，例如：愛、平安、牧人" maxlength="30" required>
    </div>
    <button class="Btn" type="submit">搜尋聖經</button>
  </div>
</form>

<div class="Tabs">
  <div class="Tabs-list" focusgroup="tablist nomemory" role="tablist" aria-label="新舊約">
    <button type="button" role="tab" id="tab-ot" aria-selected="true" focusgroupstart>舊約聖經</button>
    <button type="button" role="tab" id="tab-nt" aria-selected="false" tabindex="-1">新約聖經</button>
  </div>
  <div class="Tabs-panels">
    <div role="tabpanel" id="panel-ot" aria-labelledby="tab-ot">
      <ul class="Chips"><?php foreach ($ot as $code => $b): ?>
        <li><a class="Chip" href="<?= h(tb_url_chapter($code, 1)) ?>"><?= h($b['zh']) ?></a></li><?php endforeach; ?>
      </ul>
    </div>
    <div role="tabpanel" id="panel-nt" aria-labelledby="tab-nt" hidden="until-found">
      <ul class="Chips"><?php foreach ($nt as $code => $b): ?>
        <li><a class="Chip" href="<?= h(tb_url_chapter($code, 1)) ?>"><?= h($b['zh']) ?></a></li><?php endforeach; ?>
      </ul>
    </div>
  </div>
</div>

<form class="Pick" id="pick" action="<?= h(tb_url_chapter_index()) ?>" method="get">
  <div class="Field">
    <label class="Label" for="pick-b">經卷 / 章節</label>
    <div class="Pick-row">
      <select id="pick-b" name="b"><?php foreach ($books as $code => $b): ?>
        <option value="<?= h($code) ?>"<?= $code === 'JHN' ? ' selected' : '' ?>><?= h($b['zh']) ?></option><?php endforeach; ?>
      </select>
      <select id="pick-c" name="c" aria-label="章"><?php for ($i = 1; $i <= $books['JHN']['max']; $i++): ?>
        <option value="<?= $i ?>"<?= $i === 3 ? ' selected' : '' ?>>第 <?= $i ?> 章</option><?php endfor; ?>
      </select>
    </div>
  </div>
  <div class="Field">
    <label class="Label" for="pick-v">聖經版本</label>
    <select id="pick-v" name="v"><?php foreach (TB_VERSIONS as $code => $name): ?>
      <option value="<?= h($code) ?>"><?= h($name) ?></option><?php endforeach; ?>
    </select>
  </div>
  <button class="Btn Btn--wide" type="submit">開始閱讀</button>
</form>

<section class="Card Continue" id="continue" data-continue="chapter" hidden aria-labelledby="continue-h">
  <p class="Card-kicker" id="continue-h">繼續上次閱讀</p>
  <p class="Continue-ref" id="continue-ref"></p>
  <a class="Btn Btn--soft Btn--block" id="continue-go" href="#">繼續閱讀</a>
</section>

<p><a class="Btn Btn--soft" href="<?= h(tb_url_daily()) ?>">今天的每日經文</a></p>

<script type="application/json" id="book-data"><?= $bookJson ?></script>
<?php tb_page_end();
