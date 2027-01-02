#!/usr/bin/env bash
# 假 reload（只在 bruno-lab 模擬用）。模式：
#   noapply     不 reload、回 1（線上仍是舊設定）
#   applyfail   真的 reload、但回 1（線上已換新設定）
#   applyonce   第一次真的 reload 回 1，之後都不 reload 回 1（回復後線上卡在新設定 → 應人工接手）
#   kill        殺掉呼叫它的部署腳本（模擬改完檔、reload 前後被中斷）
M=$(cat /opt/tbv4loginsim/reload_mode)
C=/opt/tbv4loginsim/reload_count; n=$(( $(cat $C 2>/dev/null || echo 0) + 1 )); echo $n > $C
echo "fake reload（$M，第 $n 次）" >&2
case $M in
  noapply) exit 1 ;;
  applyfail) systemctl reload nginx; sleep 2; exit 1 ;;   # sleep：nginx -s reload 是送訊號就回，等 master 真的讀完新設定
  applyonce) [ $n = 1 ] && { systemctl reload nginx; sleep 2; }; exit 1 ;;
  kill) kill -9 $PPID; exit 1 ;;
esac
exit 1
