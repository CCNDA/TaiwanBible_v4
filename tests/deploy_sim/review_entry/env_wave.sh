# bruno-lab 隔離測試入口（給大沈桌機／手機實測 v4 登入）：vm05_deploy_wave_a.sh 用
TB_ROOT=/opt/tbv4review/www
PHP_VER=8.5
FPM_POOL_FILE=/etc/php/8.5/fpm/pool.d/tbv4review.conf
FPM_SOCK=/run/php/php8.5-fpm-tbv4review.sock
FPM_TEST_CMD="php-fpm8.5 -t"
FPM_RELOAD_CMD="systemctl reload php8.5-fpm"
NGINX_SITE=/etc/nginx/sites-enabled/tbv4review
NGINX_ANCHOR_RE='^[[:space:]]*server_name[[:space:]]+tbv4review\.local[[:space:]]*;'
SNIP_PREFIX=tbv4review
TB_ENV_VALUE=test
OLD_UPSTREAM=http://127.0.0.1:8080
OLD_HOST=taiwanbible.ps194.net
BACKUP_ROOT=/opt/tbv4review/bk_wave
