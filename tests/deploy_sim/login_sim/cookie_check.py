#!/usr/bin/env python3
# 模擬用：登入一次把 v4 session cookie 存檔，之後拿同一個 cookie 看頁面是「已登入／訪客（v4 登入鈕）／A 波版（舊站登入鈕）」。
#   sudo cat /etc/taiwanbible-lab/test_account_v4sso | python3 cookie_check.py login <base> <cookie 檔>
#   python3 cookie_check.py check <base> <cookie 檔>     → 印 logged／guest-v4／guest-a／other
# 帳密只從 stdin 讀、不印；cookie 檔 600，只在模擬目錄，拆除時一起刪。
import http.cookiejar, os, re, sys, urllib.error, urllib.parse, urllib.request

mode, BASE, CF = sys.argv[1], sys.argv[2].rstrip('/'), sys.argv[3]

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None

def opener(jar):
    return urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(jar))

def req(op, jar, path, data=None, headers=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    r = urllib.request.Request(BASE + path, data=body, headers=headers or {})
    try:
        resp = op.open(r, timeout=20)
    except urllib.error.HTTPError as e:
        resp = e
    for c in jar: c.secure = False   # 模擬是 http；舊站看到 X-Forwarded-Proto https 會發 Secure cookie
    return (resp.status if hasattr(resp, 'status') else resp.code), resp.headers, resp.read().decode('utf-8', 'replace')

def loc(h):
    return re.sub(r'^https?://[^/]+', '', h.get('Location') or '')

if mode == 'login':
    cred = dict(l.split('=', 1) for l in sys.stdin.read().splitlines() if '=' in l)
    jar = http.cookiejar.CookieJar(); op = opener(jar)
    s, h, _ = req(op, jar, '/auth/login?next=%2Fchapter%2FJHN%2F3')
    m = re.search(r'[?&]st=([0-9a-f]{32})', loc(h))
    if s != 302 or not m: sys.exit(f'login 第一步失敗 {s}')
    stv = m.group(1)
    s, h, b = req(op, jar, loc(h))
    if s == 302 and '/web/login.jsp' in loc(h):
        s, h, _ = req(op, jar, '/web/login_check.jsp', {'username': cred['username'], 'password': cred['password'],
                                                         'backurl': '/web/v4sso.jsp', 'p1': 'st', 'v1': stv})
        if s != 302: sys.exit(f'舊站登入失敗 {s}')
        s, h, b = req(op, jar, loc(h))
    t = re.search(r'name="tbt" value="([A-Za-z0-9_\-.]+)"', b)
    if not t: sys.exit(f'拿不到 token {s}')
    s, h, _ = req(op, jar, '/auth/callback', {'tbt': t.group(1)})
    if s != 303: sys.exit(f'callback {s}')
    v = [c.value for c in jar if c.name == 'TBV4SESS']
    if not v: sys.exit('沒有 TBV4SESS')
    fd = os.open(CF, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    os.write(fd, v[-1].encode()); os.close(fd)
    print('login ok（cookie 已存檔，不印）')
elif mode == 'check':
    v = open(CF).read().strip()
    jar = http.cookiejar.CookieJar(); op = opener(jar)
    s, h, b = req(op, jar, '/chapter/JHN/3', headers={'Cookie': 'TBV4SESS=' + v})
    if s == 200 and 'action="/auth/logout"' in b: print('logged')
    elif s == 200 and '/auth/login?next=' in b: print('guest-v4')
    elif s == 200 and '/web/login.jsp' in b: print('guest-a')
    else: print(f'other {s}')
