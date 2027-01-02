# bruno-lab 模擬 vm05（v4 登入上線演練 2027-01-02）：vm05_deploy_wave_a.sh 用
TB_ROOT=/opt/tbv4loginsim/www
PHP_VER=8.5
FPM_POOL_FILE=/etc/php/8.5/fpm/pool.d/tbv4loginsim.conf
FPM_SOCK=/run/php/php8.5-fpm-tbv4loginsim.sock
FPM_TEST_CMD="php-fpm8.5 -t"
FPM_RELOAD_CMD="systemctl reload php8.5-fpm"
NGINX_SITE=/etc/nginx/sites-enabled/tbv4loginsim
NGINX_ANCHOR_RE='^[[:space:]]*server_name[[:space:]]+tbv4loginsim\.local[[:space:]]*;'
SNIP_PREFIX=tbv4loginsim
TB_ENV_VALUE=test
OLD_UPSTREAM=http://127.0.0.1:8080
OLD_HOST=taiwanbible.ps194.net
BACKUP_ROOT=/opt/tbv4loginsim/bk_wave
