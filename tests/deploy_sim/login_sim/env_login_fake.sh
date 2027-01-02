# reload 故障演練：nginx -t 照常（真的），reload 換成假腳本（行為由 /opt/tbv4loginsim/reload_mode 決定）
. /opt/tbv4loginsim/env_login.sh
NGINX_RELOAD_CMD="bash /opt/tbv4loginsim/fake_reload.sh"
