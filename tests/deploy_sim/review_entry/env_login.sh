# bruno-lab 隔離測試入口：vm05_deploy_login.sh 用。金鑰／nonce／session 用測試站現有路徑（舊站 Tomcat 簽章用的是那把）。
TB_ROOT=/opt/tbv4review/www
FPM_POOL_FILE=/etc/php/8.5/fpm/pool.d/tbv4review.conf
FPM_SOCK=/run/php/php8.5-fpm-tbv4review.sock
JSP=/opt/tbv4review/ROOT/web/v4sso.jsp
JSP_OWNER=tomcat:tomcat
JSP_MODE=644
NGINX_SITE=/etc/nginx/sites-enabled/tbv4review
WAVE_MARK="# tbv4review-wave-a managed by vm05_deploy_wave_a.sh"
SNIP_PREFIX=tbv4review
TB_ENV_VALUE=test
BACKUP_ROOT=/opt/tbv4review/bk_login
PROBE_BASE=http://192.168.194.22:8097
PROBE_CURL="curl -s --max-time 15"
