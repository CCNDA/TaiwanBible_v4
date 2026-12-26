<?php
// 環境設定：正式／測試由「nginx 的 fastcgi_param TB_ENV」＋「Host 在正式名單」兩個條件一起決定。
// 只靠 Host 不夠（Host 是用戶端送的，打到測試站 IP 帶 Host: taiwanbible.com 就會被當正式）；
// 只靠 TB_ENV 也不夠（正式站設定被複製到別的 server 區塊時會跟著變正式）。兩個都成立才是正式，其餘一律當測試。
//   正式：不加 noindex、輸出 GA4。測試：noindex、不輸出 GA4。
declare(strict_types=1);

/** 正式網域（www 在 vm05 nginx 已 301 到不帶 www，所以只列這一個） */
const TB_PROD_HOSTS = ['taiwanbible.com'];

/** canonical 一律指正式網域（測試站也是：測試站 noindex，canonical 指向未來的正式網址） */
const TB_CANONICAL_ORIGIN = 'https://taiwanbible.com';

/** 與舊站同一個 GA4（舊站 point/ga.jsp、m/header.jsp） */
const TB_GA4_ID = 'G-D4MDB9RZZM';

/** $server 預設用 $_SERVER；測試時傳假陣列 */
function tb_env(?array $server = null): string {
    $s = $server ?? $_SERVER;
    $host = strtolower((string)($s['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:[0-9]+$/D', '', $host);
    $flag = (string)($s['TB_ENV'] ?? '');
    return ($flag === 'prod' && in_array($host, TB_PROD_HOSTS, true)) ? 'prod' : 'test';
}

function tb_is_prod(?array $server = null): bool {
    return tb_env($server) === 'prod';
}

/** 站內路徑（/chapter/JHN/3?v=NCV）→ 完整 canonical 網址；#錨點去掉 */
function tb_canonical_url(string $path): string {
    $h = strpos($path, '#');
    if ($h !== false) { $path = substr($path, 0, $h); }
    return TB_CANONICAL_ORIGIN . $path;
}
