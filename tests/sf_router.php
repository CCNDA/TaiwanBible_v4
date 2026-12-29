<?php
// tests/run_auth_session_revoke.php 用的 php -S router（只給測試，不部署）。
// 假儲存端：session 資料存在 $SFR_DIR/store.json，跨請求保留；SFR_MODE=readback 時「寫入會員資料成功後，緊接著的那一次讀取失敗，之後恢復」。
//   POST /auth/callback → 真的跑 v4/auth.php
//   GET  /__whoami      → 跑 tb_user()，回 JSON（下一次請求是不是訪客）
declare(strict_types=1);

$dir = (string)getenv('SFR_DIR');
$root = (string)getenv('SFR_ROOT');
define('SFR_MODE', (string)getenv('SFR_MODE'));
define('SFR_STORE', $dir . '/store.json');

final class SfrHandler implements SessionHandlerInterface {
    private static function load(): array {
        $j = is_file(SFR_STORE) ? json_decode((string)file_get_contents(SFR_STORE), true) : null;
        return is_array($j) ? $j : ['sessions' => [], 'fail_next_read' => false, 'triggered' => false, 'events' => []];
    }
    private static function save(array $s): void { file_put_contents(SFR_STORE, json_encode($s, JSON_UNESCAPED_UNICODE)); }
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false {
        $s = self::load();
        if ($s['fail_next_read']) {
            $s['fail_next_read'] = false;
            $s['events'][] = ['read-fail', $id];
            self::save($s);
            return false;
        }
        return $s['sessions'][$id] ?? '';
    }
    public function write(string $id, string $data): bool {
        $s = self::load();
        $s['sessions'][$id] = $data;
        $s['events'][] = ['write', $id, str_contains($data, 'u|')];
        if (SFR_MODE === 'readback' && !$s['triggered'] && str_contains($data, 'u|')) {
            $s['fail_next_read'] = true;   // 寫入成功；下一次讀取（讀回確認）暫時失敗
            $s['triggered'] = true;
        }
        self::save($s);
        return true;
    }
    public function destroy(string $id): bool {
        $s = self::load();
        unset($s['sessions'][$id]);
        $s['events'][] = ['destroy', $id];
        self::save($s);
        return true;
    }
    public function gc(int $max): int|false { return 0; }
}
session_set_save_handler(new SfrHandler(), false);

$_SERVER['TB_ENV'] = 'test';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/auth/callback') {
    require $root . '/v4/auth.php';
} elseif ($path === '/__whoami') {
    define('TB_FRONT', true);
    require $root . '/v4/inc/db.php';       // h()、tb_asset() 等（同 v4/auth.php 的載入順序）
    require $root . '/v4/inc/layout.php';
    require_once $root . '/v4/inc/auth.php';
    $u = tb_user();
    header('Content-Type: application/json');
    echo json_encode(['logged' => $u['logged'], 'username' => $u['username'] ?? null]);
} else {
    http_response_code(404);
}
