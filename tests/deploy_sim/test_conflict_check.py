#!/usr/bin/env python3
"""單獨測 vm05_deploy_wave_a.sh 裡 legacy_conflicts() 的內嵌 Python（不需要 nginx、不連任何主機）。
用法：python3 tests/deploy_sim/test_conflict_check.py [部署腳本路徑]"""
import os, subprocess, sys, tempfile
HERE = os.path.dirname(os.path.abspath(__file__))
SH = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, '..', '..', 'deploy', 'vm05_deploy_wave_a.sh')
src = open(SH, encoding='utf-8').read()
body = src[src.index('legacy_conflicts() {'):]
code = body[body.index("<<'PY'\n") + 6:body.index('\nPY\n')]
NEW = 'managed' in code          # r2 的參數是檔案清單，r3 是 site＋前綴＋根目錄
LEGACY = 'location = /web/bible/readChapter.jsp { include x; }\nlocation = /m/bible/dailyverse.jsp { include x; }\n'
D = r'/m/bible/dailyverse\.jsp(;|$)'
# (名稱, 該不該停, site 內容, 其他檔)
CASES = [
    ('雙引號 regex', 1, 'location ~* "^%s" { return 503; }' % D, {}),
    ('單引號 regex', 1, "location ~* '^%s' { return 503; }" % D, {}),
    ('不加引號 regex', 1, r'location ~ ^/m/bible/dailyverse\.jsp { return 503; }', {}),
    ('{ 在下一行', 1, "location ~* '^%s'\n{\n  return 503;\n}" % D, {}),
    ('^~ 前綴', 1, 'location ^~ /m/bible/ { return 503; }', {}),
    ('一般前綴', 1, 'location /m/bible/ { return 503; }', {}),
    ('巢狀 include 兩層', 1, 'include snippets/a.conf;', {'snippets/a.conf': 'include snippets/b.conf;', 'snippets/b.conf': "location ~* '^%s' { return 503; }" % D}),
    ('include 加引號', 1, 'include "snippets/a.conf";', {'snippets/a.conf': 'location ~* "^%s" { return 503; }' % D}),
    ('include 萬用字元', 1, 'include snippets/*.conf;', {'snippets/a.conf': 'location ~* "^%s" { return 503; }' % D}),
    ('解析不了的 regex', 1, r'location ~ "^/x\K/y" { return 503; }', {}),
    ('引號沒有結束', 1, 'location ~ "^/x { return 503; }', {}),
    ('include 的檔不存在', 1, 'include snippets/none.conf;', {}),
    ('大小寫：~* 命中大寫寫法', 1, 'location ~* "^/M/BIBLE/" { return 503; }', {}),
    ('大小寫：~ 不命中', 0, 'location ~ "^/M/BIBLE/" { return 503; }', {}),
    ('別的路徑', 0, "location ~* '^/web/main/edit2\\.jsp(;|$)' { return 404; }\nlocation / { proxy_pass http://x; }\nlocation @tomcat { proxy_pass http://x; }", {}),
    ('註解掉的規則', 0, '# location ~* "^%s" { return 503; }' % D, {}),
    ('互相 include 不會繞圈', 0, 'include snippets/a.conf;', {'snippets/a.conf': 'include snippets/b.conf;', 'snippets/b.conf': 'include snippets/a.conf;'}),
    ('自己管的片段不算', 0, 'include snippets/tbv4_wave_a.conf;', {'snippets/tbv4_wave_a.conf': 'location ^~ /m/bible/ { return 200; }'}),
    ('if 條件裡的大括號與引號', 0, 'if ($args ~* "(a|b){2}") { return 403; }\nset $x "${y}c";', {}),
]
bad = 0
for name, want, site, extra in CASES:
    with tempfile.TemporaryDirectory() as t:
        t = t.replace('\\', '/')
        os.mkdir(t + '/snippets')
        for f, c in dict(extra, **{'legacy': LEGACY, 'site': 'server {\n' + site + '\n}\n', 'chk.py': code}).items():
            open(f'{t}/{f}', 'w', encoding='utf-8', newline='\n').write(c)
        args = [t + '/site', t + '/snippets/tbv4_', t] if NEW else [t + '/site'] + [f'{t}/{f}' for f in extra]
        r = subprocess.run([sys.executable, '-X', 'utf8', t + '/chk.py', t + '/legacy'] + args, capture_output=True, text=True, encoding='utf-8')
        ok = r.returncode == want and 'Traceback' not in r.stderr
        bad += not ok
        print('PASS' if ok else 'FAIL', name, f'（rc={r.returncode}，應為 {want}）', '' if ok else (r.stdout + r.stderr).strip()[-300:])
print(f'共 {len(CASES)} 項，失敗 {bad}')
sys.exit(1 if bad else 0)
