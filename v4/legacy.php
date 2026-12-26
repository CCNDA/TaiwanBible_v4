<?php
// 舊網址入口：nginx 只把 redirects.tsv 列出的舊路徑、而且是 GET／HEAD 的請求交到這裡（deploy/nginx/）。
// 對得上 → 301 一次到位到新目錄；對不上 → X-Accel-Redirect 交回 nginx 的 internal location /__tb_old（原網址原樣給舊站 Tomcat）。
// 任何錯誤（DB 連不上等）一律交回舊站：寧可沒轉，不讓讀者看到錯誤頁。
declare(strict_types=1);
require __DIR__ . '/inc/legacy_lib.php';

function tb_legacy_db_lookup(): array {
    require_once __DIR__ . '/inc/db.php';
    return [
        'verse_by_id' => function (int $id): ?array {
            $st = tb_db()->prepare('SELECT Book, Chapter, Verse FROM chinesebible WHERE ID = ?');
            $st->execute([$id]);
            $r = $st->fetch();
            return $r ? ['book' => $r['Book'], 'chapter' => (int)$r['Chapter'], 'verse' => (int)$r['Verse']] : null;
        },
        'verse_exists' => function (string $b, int $c, int $v): bool {
            $st = tb_db()->prepare('SELECT 1 FROM chinesebible WHERE Book = ? AND Chapter = ? AND Verse = ? LIMIT 1');
            $st->execute([$b, $c, $v]);
            return (bool)$st->fetchColumn();
        },
    ];
}

try {
    $d = tb_legacy_decide(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        $_SERVER['REQUEST_URI'] ?? '/',
        (int)($_SERVER['CONTENT_LENGTH'] ?? 0),
        require __DIR__ . '/inc/redirects_table.php',
        tb_legacy_db_lookup()
    );
} catch (Throwable $e) {
    error_log('tbv4 legacy: ' . get_class($e) . ' ' . $e->getMessage());
    $d = ['action' => 'old', 'reason' => 'error'];
}

if ($d['action'] === 'redirect') {
    http_response_code(301);
    header('Location: ' . $d['location']);
    header('Cache-Control: public, max-age=3600');
    header('X-TB-Legacy: ' . $d['rule']);
    exit;
}
header('X-Accel-Redirect: /__tb_old');
header('X-TB-Legacy: old;' . $d['reason']);
exit;
