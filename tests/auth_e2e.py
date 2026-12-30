#!/usr/bin/env python3
# v4 登入（乙）端對端測試：只在 bruno-lab 跑，打 127.0.0.1:8093（v4 新目錄＋舊站 Tomcat 同一個網域）。
# 用法（測試帳號密碼從 root 600 檔經 stdin 進來，不印出、不進命令列）：
#   sudo cat /etc/taiwanbible-lab/test_account_v4sso | python3 tests/auth_e2e.py [--skip-expiry]
# 會做的寫入（都只在測試站）：舊站登入一次（specialLog、每日點數）、測 Status 時把 v4sso_t1 暫改 -2 再改回 0。
import base64, concurrent.futures, email.utils, http.cookiejar, json, re, secrets, subprocess, sys, threading, time, urllib.error, urllib.parse, urllib.request

BASE = 'http://127.0.0.1:8093'
TEST_USER = 'v4sso_t1'
cred = dict(l.split('=', 1) for l in sys.stdin.read().splitlines() if '=' in l)
USER, PW = cred['username'], cred['password']
assert USER == TEST_USER, '只能用測試帳號 v4sso_t1'

results = []
def check(cond, name, detail=''):
    results.append((bool(cond), name))
    print(('PASS ' if cond else 'FAIL ') + name + ('' if cond else '  ' + str(detail)[:200]))

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None

def session(jar=None):
    jar = jar or http.cookiejar.CookieJar()
    op = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(jar))
    return op, jar

def req(op, path, data=None, headers=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    r = urllib.request.Request(BASE + path, data=body, headers=headers or {})
    try:
        resp = op.open(r, timeout=20)
    except urllib.error.HTTPError as e:
        resp = e
    # 測試站 8093 是 http，而舊站 Tomcat 看到 X-Forwarded-Proto https 會發 Secure 的 JSESSIONID；
    # 測試用的 cookie jar 照樣送回去（模擬正式站 https）。只影響測試程式本身。
    for j in [h for h in op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor)]:
        for c in j.cookiejar: c.secure = False
    return resp.status if hasattr(resp, 'status') else resp.code, resp.headers, resp.read().decode('utf-8', 'replace')

def loc(h):
    l = h.get('Location') or ''
    return re.sub(r'^https?://[^/]+', '', l)   # 只看路徑（同網域）

def cookie(jar, name):
    for c in jar:
        if c.name == name: return c
    return None

def payload(tbt):
    p = tbt.split('.')[0]
    return json.loads(base64.urlsafe_b64decode(p + '=' * (-len(p) % 4)))

def tbt_state(tbt):
    return payload(tbt).get('s', '') if tbt else ''

def tbt_of(body):
    m = re.search(r'name="tbt" value="([A-Za-z0-9_\-.]+)"', body)
    return m.group(1) if m else None

def mysql(sql):
    subprocess.run(['sudo', 'mariadb', 'jackpu_main', '-e', sql], check=True)

def flow_to_token(op, jar, nxt='/chapter/JHN/3', login=True):
    """v4 登入 → 舊站（必要時登入）→ 拿到自動送出表單裡的 token。回 (token, state)。"""
    s, h, _ = req(op, '/auth/login?next=' + urllib.parse.quote(nxt, safe=''))
    m = re.search(r'[?&]st=([0-9a-f]{32})&', loc(h))
    l = loc(h)
    if s != 302 or not m: return None, None, (s, l)
    stv = m.group(1)   # 這次的 state（cookie 裡可能還有別的視窗進行中的 state）
    s, h, b = req(op, l)
    if s == 302 and loc(h) == login_url(stv):
        if not login: return None, stv, (s, loc(h))
        s, h, _ = req(op, '/web/login_check.jsp', login_form(stv))
        if s != 302 or loc(h) != '/web/v4sso.jsp?st=' + stv: return None, stv, ('login', s, loc(h))
        s, h, b = req(op, loc(h))
    return tbt_of(b), stv, (s, loc(h))

def login_url(stv):
    return '/web/login.jsp?backurl=/web/v4sso.jsp&p1=st&v1=' + stv

def login_form(stv):
    # 照舊站 loginBox.jsp 的隱藏欄位送：backurl＋p1/v1（login_check 依這兩個補回 ?st=）
    return {'username': USER, 'password': PW, 'backurl': '/web/v4sso.jsp', 'p1': 'st', 'v1': stv}

def states(jar):
    c = cookie(jar, 'tbv4_st')
    return [e.split('-')[0] for e in c.value.split('.')] if c and c.value else []

def stc(state, age=0):
    """手動送的 state cookie：state 加上按登入的時間（age 秒前）"""
    return {'Cookie': f'tbv4_st={state}-{int(time.time()) - age}'}

# ── 1. 正向：從沒登入到登入 v4 ──
op, jar = session()
s, h, b = req(op, '/chapter/JHN/3')
check(s == 200 and '/auth/login?next=%2Fchapter%2FJHN%2F3' in b, '訪客頁的登入連結帶目前頁', s)
check(cookie(jar, 'TBV4SESS') is None, '訪客不會被發 v4 session cookie')

s, h, b = req(op, '/auth/login?next=%2Fchapter%2FJHN%2F3')
l = loc(h)
st = cookie(jar, 'tbv4_st')
stv1 = (states(jar) or [''])[0]
check(s == 302 and re.fullmatch(r'/web/v4sso\.jsp\?st=[0-9a-f]{32}&next=%2Fchapter%2FJHN%2F3', l or ''), '/auth/login 轉舊站 v4sso.jsp 帶 st 與 next', (s, l))
check(st is not None and st.path == '/auth/' and st.has_nonstandard_attr('HttpOnly'), 'state cookie 只送 /auth/、HttpOnly', st and (st.path, st._rest))
check('samesite=lax' in (h.get('Set-Cookie') or '').lower(), 'state cookie SameSite=Lax', h.get('Set-Cookie'))
check('no-store' in (h.get('Cache-Control') or ''), '/auth/login 不快取')

s, h, b = req(op, l)
check(s == 302 and loc(h) == login_url(stv1), '舊站沒登入 → 舊站登入頁，回跳 /web/v4sso.jsp 並以 p1/v1 帶這次的 st', (s, loc(h)))
s, h, b = req(op, '/web/login_check.jsp', login_form(stv1))
check(s == 302 and loc(h) == '/web/v4sso.jsp?st=' + stv1, '舊站 login_check 登入成功回 v4sso.jsp?st=（自己的 st）', (s, loc(h)))
s, h, b = req(op, loc(h))
tok = tbt_of(b)
check(s == 200 and tok and 'action="/auth/callback"' in b and 'method="post"' in b, 'v4sso.jsp 回自動送出的 POST 表單（token 不在網址）', s)
check('no-store' in (h.get('Cache-Control') or '') and h.get('Referrer-Policy') == 'no-referrer', 'v4sso.jsp no-store＋no-referrer')
pl = payload(tok) if tok else {}
check(pl.get('aud') == 'tbv4' and pl.get('u') == TEST_USER and pl.get('x') == '/chapter/JHN/3' and pl.get('s') == stv1, 'token 內容：aud/u/x/s 正確', {k: pl.get(k) for k in ('aud', 'x')})
check('e' not in pl and not any('pass' in k.lower() for k in pl), 'token 不帶 Email、不帶任何密碼欄', list(pl))
check(isinstance(pl.get('t'), int) and abs(pl['t'] - time.time()) < 10, 'token 簽發時間正確')

s, h, b = req(op, '/auth/callback', {'tbt': tok})
sc = h.get_all('Set-Cookie') or []
check(s == 303 and loc(h) == '/chapter/JHN/3', 'callback 303 回原頁', (s, loc(h)))
sess = [c for c in sc if c.startswith('TBV4SESS=')]
check(sess and 'httponly' in sess[-1].lower() and 'samesite=lax' in sess[-1].lower() and 'path=/' in sess[-1].lower(), 'v4 session cookie HttpOnly＋SameSite=Lax＋path=/', sess)
check(any(c.startswith('tbv4_st=') and ('deleted' in c or 'expires=thu, 01 jan 1970' in c.lower() or 'max-age=0' in c.lower()) for c in sc), 'state cookie 用完即清', sc)

s, h, b = req(op, '/chapter/JHN/3')
check(s == 200 and 'v4登入測試' in b and 'action="/auth/logout"' in b, '登入後 v4 頁顯示名字與登出鈕', s)
check('private' in (h.get('Cache-Control') or '') and 'Cookie' in (h.get('Vary') or ''), '登入後頁面 Cache-Control private＋Vary: Cookie', (h.get('Cache-Control'), h.get('Vary')))
check(USER not in b, '頁面不顯示帳號本身（只顯示名字）')
csrf = re.search(r'name="csrf" value="([0-9a-f]{32})"', b)

# ── 2. 重放：同一張 token 帶對的 state 再送一次 ──
op2, jar2 = session()
s, h, b = req(op2, '/auth/callback', {'tbt': tok}, stc(stv1))
check(s == 400 and '代碼：replay' in b and not any(c.startswith('TBV4SESS=') for c in (h.get_all('Set-Cookie') or [])), '重放：同一張 token 第二次被拒（replay）', s)

# ── 3. 竄改 ──
p64, s64 = tok.split('.')
evil = dict(pl, u='admin')
ep = base64.urlsafe_b64encode(json.dumps(evil, ensure_ascii=False, separators=(',', ':')).encode()).decode().rstrip('=')
s, h, b = req(op2, '/auth/callback', {'tbt': ep + '.' + s64}, stc(stv1))
check(s == 400 and '代碼：sig' in b, '竄改：改帳號沿用簽章 → sig', s)
s2 = s64[:-2] + ('AA' if s64[-2:] != 'AA' else 'BA')
s, h, b = req(op2, '/auth/callback', {'tbt': p64 + '.' + s2}, stc(stv1))
check(s == 400 and ('代碼：sig' in b or '代碼：format' in b), '竄改：改簽章 → 拒絕', s)
s, h, b = req(op2, '/auth/callback', {'tbt': ''}, stc(stv1))
check(s == 400 and '代碼：format' in b, '空 token → format', s)
s, h, b = req(op2, '/auth/callback?' + urllib.parse.urlencode({'tbt': tok}))
check(s == 405, 'GET /auth/callback → 405（token 只收 POST）', s)
s, h, b = req(op2, '/auth/login', {'next': '/chapter/'})
check(s == 405, 'POST /auth/login → 405', s)

# ── 4. state 對不上（login CSRF：別人的 token 塞給你）＋舊站已登入不再問密碼 ──
tok2, st2, info = flow_to_token(op, jar, '/verse/JHN/3/16', login=False)
check(tok2 is not None, '舊站已登入：再按 v4 登入直接拿到 token（不再輸入密碼）', info)
s, h, b = req(op2, '/auth/callback', {'tbt': tok2}, stc('0' * 32))
check(s == 400 and '代碼：state' in b, 'state 與 cookie 不同 → state', s)
s, h, b = req(op2, '/auth/callback', {'tbt': tok2})
check(s == 400 and '代碼：state' in b, '沒有 state cookie（別的瀏覽器）→ state', s)
op3, jar3 = session()
s, h, b = req(op3, '/auth/callback', {'tbt': tok2}, stc(st2))
check(s == 303 and loc(h) == '/verse/JHN/3/16', 'state 錯的嘗試不會燒掉 token：帶對的 state 仍可用一次', (s, loc(h)))

# ── 5. 回跳網址只能是 v4 站內路徑 ──
for bad in ['https://evil.example/', '//evil.example/x', '/web/first.jsp', '/chapter/../web/x', 'javascript:alert(1)', '/\\evil.example']:
    s, h, b = req(op2, '/auth/login?next=' + urllib.parse.quote(bad, safe=''))
    check(s == 302 and loc(h).endswith('&next=%2Fchapter%2F'), '/auth/login 擋掉 next=' + bad, loc(h))
for bad in ['https://evil.example/', '//evil.example/chapter/', '/web/first.jsp']:
    s, h, b = req(op, '/web/v4sso.jsp?st=' + 'a' * 32 + '&next=' + urllib.parse.quote(bad, safe=''))
    t = tbt_of(b)
    check(s == 200 and t and payload(t)['x'] == '/chapter/', 'v4sso.jsp 擋掉 next=' + bad + '（改回 /chapter/）', (s, t and payload(t).get('x')))
s, h, b = req(op, '/web/v4sso.jsp?st=xyz&next=%2Fchapter%2F')
check(s == 302 and loc(h) == '/chapter/' and tbt_of(b) is None, 'v4sso.jsp st 格式錯 → 不簽、回 /chapter/', (s, loc(h)))
s, h, b = req(op, '/web/v4sso.jsp')
check(s == 302 and loc(h) == '/chapter/' and tbt_of(b) is None, 'v4sso.jsp 沒有進行中的流程 → 不簽、回 /chapter/', (s, loc(h)))
s, h, b = req(op2, '/web/login_check.jsp', {'username': USER, 'password': PW, 'backurl': 'https://evil.example/'})
check(s == 302 and 'evil' not in (h.get('Location') or ''), '舊站 login_check 的 backurl 外站已擋（sqli38 在測試站）', h.get('Location'))

# ── 6. 停權：已登入的帳號被改 Status=-2 後不再發 token ──
try:
    mysql("update Member set Status=-2 where Username='v4sso_t1'")
    t3, _, info = flow_to_token(op, jar, '/daily/', login=False)
    check(t3 is None, 'Status=-2：v4sso.jsp 不發 token', info)
finally:
    mysql("update Member set Status=0 where Username='v4sso_t1'")

# ── 7. 過期：拿到 token 61 秒後才送 ──
if '--skip-expiry' not in sys.argv:
    t4, st4, info = flow_to_token(op, jar, '/daily/', login=False)
    time.sleep(62)
    op4, _ = session()
    s, h, b = req(op4, '/auth/callback', {'tbt': t4}, stc(st4 or ''))
    check(s == 400 and '代碼：expired' in b, '過期：62 秒後送 → expired', s)

# ── 8. 登出 ──
s, h, b = req(op, '/auth/logout', {'csrf': '0' * 32})
check(s == 403, '登出：CSRF token 錯 → 403', s)
s, h, b = req(op, '/auth/logout', {})
check(s == 403, '登出：沒帶 CSRF token → 403', s)
s, h, b = req(op, '/chapter/JHN/3')
check('v4登入測試' in b, '失敗的登出不影響登入狀態')
s, h, b = req(op, '/auth/logout', {'csrf': csrf.group(1) if csrf else ''})
check(s == 303 and loc(h) == '/web/logout.jsp', '登出：303 到舊站 logout.jsp（一併登出舊站）', (s, loc(h)))
s, h, b = req(op, '/chapter/JHN/3')
check(s == 200 and 'v4登入測試' not in b and '/auth/login?next=' in b, '登出後回到訪客', s)
req(op, '/web/logout.jsp')
s, h, b = req(op, '/web/v4sso.jsp?st=' + 'b' * 32 + '&next=%2Fchapter%2F')
check(s == 302 and loc(h) == login_url('b' * 32), '舊站也已登出：v4sso.jsp 要求重新登入', (s, loc(h)))

# ── 9. 同一個瀏覽器兩個視窗各按登入、交錯送出（小薇 12/30 驗收第 5 點）──
def two_windows(order):
    opw, jarw = session()
    pages = {'A': '/chapter/JHN/3', 'B': '/daily/'}
    stw = {}
    for w in ('A', 'B'):   # A 先按、B 後按，兩個登入頁都停著
        s, h, _ = req(opw, '/auth/login?next=' + urllib.parse.quote(pages[w], safe=''))
        m = re.search(r'[?&]st=([0-9a-f]{32})&', loc(h))
        stw[w] = m and m.group(1)
        s, h, _ = req(opw, loc(h))
        check(s == 302 and loc(h) == login_url(stw[w] or ''), f'[{order}] 視窗 {w}：舊站登入頁帶自己的 st', (s, loc(h)))
    check(states(jarw) == [stw['A'], stw['B']], f'[{order}] 後按的 B 沒有蓋掉 A：cookie 裡兩個 state 都在', states(jarw))
    for w in order:
        s, h, _ = req(opw, '/web/login_check.jsp', login_form(stw[w]))
        check(s == 302 and loc(h) == '/web/v4sso.jsp?st=' + stw[w], f'[{order}] 送出 {w}：login_check 回 v4sso.jsp?st=（{w} 的）', (s, loc(h)))
        s, h, b = req(opw, loc(h))
        t = tbt_of(b)
        pl = payload(t) if t else {}
        check(pl.get('s') == stw[w] and pl.get('x') == pages[w], f'[{order}] 送出 {w}：token 的 s／x 是 {w} 自己的', {k: pl.get(k) for k in ('x',)})
        s, h, b = req(opw, '/auth/callback', {'tbt': t or ''})
        check(s == 303 and loc(h) == pages[w], f'[{order}] 送出 {w}：回到 {w} 的頁 {pages[w]}', (s, loc(h)))
    check(states(jarw) == [], f'[{order}] 兩個都用完：state cookie 清空', states(jarw))
    s, h, b = req(opw, '/daily/')
    check(s == 200 and 'v4登入測試' in b, f'[{order}] 兩個視窗都是登入狀態', s)
    req(opw, '/web/logout.jsp')
two_windows('AB')
two_windows('BA')

# ── 10. 找不到對應 state → 「登入沒有完成」頁＋再登入一次（回原頁）──
opx, jarx = session()
s, h, _ = req(opx, '/auth/login?next=%2Fverse%2FJHN%2F3%2F16')
stx = re.search(r'[?&]st=([0-9a-f]{32})&', loc(h)).group(1)
tx, _, info = flow_to_token(opx, jarx, '/daily/')                    # 另一個視窗走完舊站登入拿到 token（還沒送）
s, h, b = req(opx, '/auth/callback', {'tbt': tx}, stc(stx))   # 這個瀏覽器的 cookie 裡沒有那個 state
check(s == 400 and '登入沒有完成' in b and '代碼：state' in b, '對不上的 state → 「登入沒有完成」頁（state）', s)
check('/auth/login?next=%2Fdaily%2F' in b, '「再登入一次」回到原本那一頁，不是 /chapter/', re.findall(r'/auth/login\?next=[^"]*', b))
s, h, b = req(opx, '/web/v4sso.jsp?st=' + 'c' * 32)                  # 舊站已登入，但這個 st 沒有對照（停太久／舊站 session 換了）
check(s == 200 and tbt_of(b) is None and 'name="err" value="pending"' in b and 'action="/auth/callback"' in b, 'v4sso.jsp 找不到 st 的對照 → 不簽 token、轉 v4 失敗頁', s)
s, h, b = req(opx, '/auth/callback', {'err': 'pending'})
check(s == 400 and '登入沒有完成' in b and '代碼：pending' in b and '再登入一次' in b, 'callback err=pending → 「登入沒有完成」頁＋再登入一次', s)
s, h, b = req(opx, '/auth/callback', {'tbt': tx}, stc(tbt_state(tx)))
check(s == 303 and loc(h) == '/daily/', '失敗嘗試沒有燒掉別人的 token：帶對的 state 仍可用', (s, loc(h)))
req(opx, '/web/logout.jsp')

# ── 11. 完成 B 不會延長 A 的期限（大沈 12/30 審 1fa16c3）──
def st_expiry(h):
    """回應裡 tbv4_st 的到期時間（epoch 秒）；沒設回 None"""
    for c in h.get_all('Set-Cookie') or []:
        m = re.match(r'tbv4_st=[^;]+;.*?expires=([^;]+)', c, re.I)
        if m: return email.utils.parsedate_to_datetime(m.group(1)).timestamp()
    return None
opy, jary = session()
s, h, _ = req(opy, '/auth/login?next=%2Fchapter%2FJHN%2F3')          # A
expA = st_expiry(h); stA = states(jary)[0]; tA0 = time.time()
time.sleep(4)
tB, stB, info = flow_to_token(opy, jary, '/daily/')                   # B 走完舊站登入
expB = cookie(jary, 'tbv4_st').expires
time.sleep(3)
s, h, b = req(opy, '/auth/callback', {'tbt': tB or ''})
expAfter = st_expiry(h)
check(s == 303 and states(jary) == [stA], '完成 B 後清單只剩 A', (s, states(jary)))
check(expA and expAfter and abs(expAfter - expA) < 1, '完成 B 後 cookie 到期仍是 A 原本的截止時間（沒有延長）', (expA, expAfter))
# 用真的 token，把 cookie 裡的時間往回撥，驗伺服器自己擋逾時（不只靠瀏覽器丟 cookie）
tC, stC, info = flow_to_token(opy, jary, '/daily/', login=False)
opz, _ = session()
s, h, b = req(opz, '/auth/callback', {'tbt': tC or ''}, stc(stC or '', 601))
check(s == 400 and '代碼：state' in b and '/auth/login?next=%2Fdaily%2F' in b, '按登入 601 秒後才送：state 失敗，再登入一次回原頁', s)
s, h, b = req(opz, '/auth/callback', {'tbt': tC or ''}, stc(stC or '', 590))
check(s == 303 and loc(h) == '/daily/', '按登入 590 秒後送：仍可登入', (s, loc(h)))
req(opy, '/web/logout.jsp')

# ── 12. 同一個 st 同時送多次，舊站只簽一張 token ──
counts = []
for _ in range(3):
    opc, jarc = session()
    sts = []
    for i in range(5):                                                # 沒登入時先放 5 個 st 進對照表
        st_i = secrets.token_hex(16); sts.append(st_i)
        req(opc, '/web/v4sso.jsp?st=' + st_i + '&next=%2Fdaily%2F')
    req(opc, '/web/login_check.jsp', login_form(sts[0]))
    ck = {'Cookie': '; '.join(f'{c.name}={c.value}' for c in jarc)}
    for st_i in sts:
        gate = threading.Barrier(8)
        def hit(_i):
            o, _j = session(); gate.wait()
            return tbt_of(req(o, '/web/v4sso.jsp?st=' + st_i, headers=ck)[2]) is not None
        with concurrent.futures.ThreadPoolExecutor(8) as ex: counts.append(sum(ex.map(hit, range(8))))
    req(opc, '/web/logout.jsp')
check(counts == [1] * 15, '同一個 st 同時 8 個請求 × 15 組：每組只簽一張 token', counts)

n_ok = sum(1 for ok, _ in results if ok)
print(f'auth e2e: pass {n_ok}, fail {len(results) - n_ok}')
sys.exit(0 if n_ok == len(results) else 1)
