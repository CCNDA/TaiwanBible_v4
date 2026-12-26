<?php
// 自動產生，不要手改：來源 docs/redirects.tsv（sha256 前 12 碼 5f4942d03fea），產生器 tools/gen_redirects.php
declare(strict_types=1);

return array (
  0 => 
  array (
    'id' => 'chapter',
    'wave' => 'A',
    'paths' => 
    array (
      0 => '/web/bible/readChapter.jsp',
      1 => '/m/bible/readChapter.jsp',
      2 => '/bible/readChapter.jsp',
    ),
    'require' => 
    array (
      'Book' => NULL,
      'Chapter' => NULL,
    ),
    'allow' => 
    array (
      0 => 'Version',
      1 => 'Verse',
    ),
    'resolver' => 'chapter',
    'target' => '/chapter/{book}/{chapter}',
  ),
  1 => 
  array (
    'id' => 'verse-bcv',
    'wave' => 'A',
    'paths' => 
    array (
      0 => '/web/bibleenglish/chineseVerse.jsp',
    ),
    'require' => 
    array (
      'Book' => NULL,
      'Chapter' => NULL,
      'Verse' => NULL,
    ),
    'allow' => 
    array (
    ),
    'resolver' => 'verse_bcv',
    'target' => '/verse/{book}/{chapter}/{verse}',
  ),
  2 => 
  array (
    'id' => 'verse-id',
    'wave' => 'A',
    'paths' => 
    array (
      0 => '/web/bibleenglish/chineseVerse.jsp',
    ),
    'require' => 
    array (
      'ID' => NULL,
    ),
    'allow' => 
    array (
    ),
    'resolver' => 'verse_id',
    'target' => '/verse/{book}/{chapter}/{verse}',
  ),
  3 => 
  array (
    'id' => 'verse-tool',
    'wave' => 'A',
    'paths' => 
    array (
      0 => '/m/bible/bibleVerseTool.jsp',
    ),
    'require' => 
    array (
      'action' => 'submit',
      'Book' => NULL,
      'Chapter' => NULL,
      'Verse' => NULL,
    ),
    'allow' => 
    array (
    ),
    'resolver' => 'verse_bcv_num',
    'target' => '/verse/{book}/{chapter}/{verse}',
  ),
  4 => 
  array (
    'id' => 'daily-id',
    'wave' => 'A',
    'paths' => 
    array (
      0 => '/web/bible/dailyverse.jsp',
      1 => '/m/bible/dailyverse.jsp',
    ),
    'require' => 
    array (
      'ID' => NULL,
    ),
    'allow' => 
    array (
      0 => 'date',
    ),
    'resolver' => 'verse_id_daily',
    'target' => '/verse/{book}/{chapter}/{verse}',
  ),
  5 => 
  array (
    'id' => 'daily-date',
    'wave' => 'A',
    'paths' => 
    array (
      0 => '/web/bible/dailyverse.jsp',
      1 => '/m/bible/dailyverse.jsp',
    ),
    'require' => 
    array (
      'date' => NULL,
    ),
    'allow' => 
    array (
    ),
    'resolver' => 'daily_date',
    'target' => '/daily/{date}',
  ),
  6 => 
  array (
    'id' => 'daily-today',
    'wave' => 'A',
    'paths' => 
    array (
      0 => '/web/bible/dailyverse.jsp',
      1 => '/m/bible/dailyverse.jsp',
    ),
    'require' => 
    array (
    ),
    'allow' => 
    array (
    ),
    'resolver' => 'daily_today',
    'target' => '/daily/',
  ),
);
