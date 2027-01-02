# bruno-lab 模擬 vm05：vm05_deploy_login.sh 用。金鑰／nonce／session 用測試站現有的實際路徑（舊站 Tomcat 與 auth.php 讀的是這些），
# 舊站 v4sso.jsp 放模擬目錄（測試站 Tomcat 已有同一版 v4sso.jsp，不覆蓋）。
TB_ROOT=/opt/tbv4loginsim/www
FPM_POOL_FILE=/etc/php/8.5/fpm/pool.d/tbv4loginsim.conf
FPM_SOCK=/run/php/php8.5-fpm-tbv4loginsim.sock
JSP=/opt/tbv4loginsim/ROOT/web/v4sso.jsp
JSP_OWNER=tomcat:tomcat
JSP_MODE=644
NGINX_SITE=/etc/nginx/sites-enabled/tbv4loginsim
WAVE_MARK="# tbv4loginsim-wave-a managed by vm05_deploy_wave_a.sh"
SNIP_PREFIX=tbv4loginsim
TB_ENV_VALUE=test
BACKUP_ROOT=/opt/tbv4loginsim/bk_login
# 實際路由回讀打模擬 site（http）
PROBE_BASE=http://127.0.0.1:8095
PROBE_CURL="curl -s --max-time 15"
