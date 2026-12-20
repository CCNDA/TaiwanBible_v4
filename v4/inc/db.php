<?php
// 新版台灣聖經網：資料庫連線（唯讀）
// 走 unix socket 認證（MariaDB 帳號 www-data@localhost IDENTIFIED VIA unix_socket），
// 程式裡沒有任何密碼；權限只開 jackpu_main.chinesebible、cniv_book 的 SELECT。
declare(strict_types=1);

function tb_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=jackpu_main;charset=utf8mb4',
            'www-data', null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
        );
        // 單一查詢超過 5 秒就中止，避免拖慢共用的資料庫
        $pdo->exec('SET SESSION max_statement_time=5');
    }
    return $pdo;
}

// 譯本：欄位名只能從這份白名單取，絕不把使用者輸入直接當欄位名
const TB_VERSIONS = [
    'UNV'  => '和合本（繁體）',
    'NCV'  => '新譯本',
    'LU'   => '呂振中譯本',
    'CNLT' => '新普及譯本',
    'CCB'  => '當代譯本',
];

function tb_version(?string $v): string {
    return ($v !== null && isset(TB_VERSIONS[$v])) ? $v : 'UNV';
}

/** 66 卷書：[Code => ['zh'=>中文名, 'max'=>章數, 'id'=>序號]] */
function tb_books(): array {
    static $books = null;
    if ($books === null) {
        $books = [];
        foreach (tb_db()->query('SELECT ID, Code, Chinese, MaxChapter FROM cniv_book ORDER BY ID') as $r) {
            $books[$r['Code']] = ['zh' => $r['Chinese'], 'max' => (int)$r['MaxChapter'], 'id' => (int)$r['ID']];
        }
    }
    return $books;
}

function h(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
