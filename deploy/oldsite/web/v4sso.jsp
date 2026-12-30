<%@ include file="/web/include/dbLoader.jsp" %>
<%@ include file="/web/include/util.jsp" %>
<%@ include file="/web/include/authToken.jsp" %>
<%@ page contentType="text/html; charset=UTF-8" %>
<%@ page import="java.util.*,java.nio.charset.StandardCharsets,java.nio.file.*,javax.crypto.Mac,javax.crypto.spec.SecretKeySpec,java.security.SecureRandom,java.util.regex.Pattern" %>
<%!
// 2026-12-27 小布（票 1221671980614421，熊哥 12/26 按 v4login:yi）：v4 會員登入（乙）＝舊站當登入入口。
// v4 的 /auth/login 帶 st（state）與 next 過來；沒登入先走舊站登入頁（login() 照舊），登入後簽一張 token，
// 用自動送出的 POST 表單交給同網域的 /auth/callback（v4）。token 不進網址，所以不會留在 nginx log 與瀏覽紀錄。
// 格式＝loveuno.jsp 的 TBT v1：b64url(payload) . b64url(HMAC-SHA256(key, b64url(payload)))，aud 改 tbv4，另加 s（state）、x（回跳路徑）、nm（顯示名）；不帶 Email。
// 🔴 金鑰是 v4 專用的一把：環境變數 TBV4_TBT_KEY，沒有就讀 V4T_KEY_FILE；64 個十六進位字。
//    與愛諾園（LOVEUNO_TBT_KEY）、台灣聖經網 SSO（ES256）、記住我（tbtk）都不同，換其中一把不影響另一把。
// 🔴 回跳只會到「本站」的 v4 新目錄路徑（白名單與 v4 inc/auth.php 的 tb_auth_next_ok 同一條規則），不讀任何主機名。
// 任何失敗都只導 v4 聖經閱讀首頁（訪客），不簽 token。
static final String V4T_KEY_FILE = "/etc/taiwanbible/tbv4_tbt.key";
static final String V4T_DEFAULT_NEXT = "/chapter/";
static final Pattern V4T_NEXT = Pattern.compile("^/(chapter|verse|daily)/[A-Za-z0-9/_.\\-]{0,150}(\\?[A-Za-z0-9=&_.\\-]{0,100})?$");
static final Pattern V4T_ST = Pattern.compile("^[0-9a-f]{32}$");
static final SecureRandom V4T_RNG = new SecureRandom();
// 2026-12-30 小布（小薇驗收第 5 點：同一個瀏覽器兩個視窗各按登入，後按的蓋掉先按的 st／next，A 被帶到 B 的頁）：
// 改成 st→next 對照表（舊站 session 的 tbV4Pend，以 st 為鍵、每筆 30 分鐘、最多 5 筆），st 經登入頁的 p1/v1 帶回來。
// 30 分鐘刻意比 v4 的 state cookie（10 分鐘）長：在登入頁停太久時這裡仍簽得出帶原頁的 token，由 v4 判 state 逾時並讓「再登入一次」回原頁；
// 真正的 10 分鐘限制在 v4 那邊（cookie 過期＝state 對不上），這裡放寬不會讓逾時的登入過關。
static final String V4T_PEND = "tbV4Pend";
static final int V4T_PEND_MAX = 5;
static final long V4T_PEND_TTL = 1800L;

/** 取出（必要時建立）對照表並清掉超過 30 分鐘（V4T_PEND_TTL）的；值＝"簽入秒|next" */
@SuppressWarnings("unchecked")
static LinkedHashMap<String, String> v4tPend(HttpSession ses, long now) {
  Object o = ses.getAttribute(V4T_PEND);
  LinkedHashMap<String, String> m = (o instanceof LinkedHashMap) ? (LinkedHashMap<String, String>) o : new LinkedHashMap<String, String>();
  Iterator<Map.Entry<String, String>> it = m.entrySet().iterator();
  while (it.hasNext()) {
    Map.Entry<String, String> e = it.next();
    long t = -1;
    try { t = Long.parseLong(e.getValue().substring(0, e.getValue().indexOf('|'))); } catch (Exception ex) { t = -1; }
    if (t < 0 || now - t > V4T_PEND_TTL || now < t) it.remove();
  }
  return m;
}

static String v4tNext(String n) {
  if (n == null || n.length() > 260 || !V4T_NEXT.matcher(n).matches()) return null;
  if (n.contains("//") || n.contains("..")) return null;
  return n;
}

static byte[] v4tKey() {
  try {
    String hex = System.getenv("TBV4_TBT_KEY");
    if (hex == null || hex.trim().isEmpty()) {
      Path p = Paths.get(V4T_KEY_FILE);
      if (!Files.isReadable(p)) return null;
      hex = new String(Files.readAllBytes(p), StandardCharsets.US_ASCII);
    }
    hex = hex.trim();
    if (!hex.matches("[0-9a-fA-F]{64}")) return null;
    byte[] k = new byte[32];
    for (int i = 0; i < 32; i++) k[i] = (byte) Integer.parseInt(hex.substring(i * 2, i * 2 + 2), 16);
    return k;
  } catch (Exception e) {
    return null;
  }
}

static String v4tB64(byte[] b) {
  return Base64.getUrlEncoder().withoutPadding().encodeToString(b);
}

static String v4tJsonStr(String s) {
  StringBuilder sb = new StringBuilder("\"");
  for (int i = 0; i < s.length(); i++) {
    char c = s.charAt(i);
    if (c == '"') sb.append("\\\"");
    else if (c == '\\') sb.append("\\\\");
    else if (c < 0x20 || c == 0x7f || c == 0x2028 || c == 0x2029) sb.append(String.format("\\u%04x", (int) c));
    else sb.append(c);
  }
  return sb.append('"').toString();
}

// 與 loveuno.jsp 的 tbtUserOk 相同：1～64 字、無孤立代理字元、無控制字元、頭尾無空白
static boolean v4tUserOk(String u) {
  if (u == null || u.isEmpty()) return false;
  if (!u.equals(u.strip())) return false;
  int n = 0;
  for (int i = 0; i < u.length(); ) {
    int cp = u.codePointAt(i);
    if (Character.isSurrogate((char) cp) && cp <= 0xFFFF) return false;
    if (Character.isISOControl(cp)) return false;
    i += Character.charCount(cp);
    n++;
  }
  return n <= 64;
}

// 顯示名：去掉控制字元與孤立代理字元、最多 40 字（Member.Name 是 varchar(40)）
static String v4tName(String s) {
  if (s == null) return "";
  StringBuilder sb = new StringBuilder();
  int n = 0;
  for (int i = 0; i < s.length() && n < 40; ) {
    int cp = s.codePointAt(i);
    i += Character.charCount(cp);
    if ((Character.isSurrogate((char) cp) && cp <= 0xFFFF) || Character.isISOControl(cp) || cp == 0x2028 || cp == 0x2029) continue;
    sb.appendCodePoint(cp);
    n++;
  }
  return sb.toString().strip();
}

static String v4tToken(byte[] key, String u, String nm, String st, String next) throws Exception {
  byte[] nb = new byte[16];
  V4T_RNG.nextBytes(nb);
  StringBuilder n = new StringBuilder();
  for (byte b : nb) n.append(String.format("%02x", b & 0xff));
  long t = System.currentTimeMillis() / 1000L;
  String json = "{\"v\":1,\"aud\":\"tbv4\",\"u\":" + v4tJsonStr(u) + ",\"nm\":" + v4tJsonStr(nm)
      + ",\"s\":\"" + st + "\",\"x\":" + v4tJsonStr(next) + ",\"t\":" + t + ",\"n\":\"" + n + "\"}";
  String p64 = v4tB64(json.getBytes(StandardCharsets.UTF_8));
  Mac mac = Mac.getInstance("HmacSHA256");
  mac.init(new SecretKeySpec(key, "HmacSHA256"));
  return p64 + "." + v4tB64(mac.doFinal(p64.getBytes(StandardCharsets.US_ASCII)));
}
%>
<%
  response.setHeader("Cache-Control", "no-store");
  response.setHeader("CDN-Cache-Control", "no-store");
  response.setHeader("Referrer-Policy", "no-referrer");
  response.setHeader("X-Frame-Options", "DENY");

  // 1. st 一定在網址上：從 v4 來時帶 st＋next（存進對照表），從舊站登入頁回來時只帶 st（login_check 依 p1/v1 補回 ?st=）
  String st = request.getParameter("st");
  if (st == null) { response.sendRedirect(V4T_DEFAULT_NEXT); return; }   // 不是從 v4 登入按鈕來的
  if (!V4T_ST.matcher(st).matches()) { response.sendRedirect(V4T_DEFAULT_NEXT); return; }
  session.removeAttribute("tbV4St");     // 12/27 版單一欄位，已不用；順手清掉
  session.removeAttribute("tbV4Next");
  String next;
  long nowS = System.currentTimeMillis() / 1000L;
  synchronized (session) {   // 兩個視窗同時進來時，對照表的讀改寫不要交錯
    LinkedHashMap<String, String> pend = v4tPend(session, nowS);
    if (request.getParameter("next") != null) {
      String pNext = v4tNext(request.getParameter("next"));
      pend.remove(st);
      pend.put(st, nowS + "|" + (pNext != null ? pNext : V4T_DEFAULT_NEXT));
      while (pend.size() > V4T_PEND_MAX) { Iterator<String> it = pend.keySet().iterator(); it.next(); it.remove(); }
    }
    String e = pend.get(st);
    next = e == null ? null : v4tNext(e.substring(e.indexOf('|') + 1));
    session.setAttribute(V4T_PEND, pend);
  }
  // 2. 沒登入：先試記住我（tbtk），再不行就去舊站登入頁；登入後回到這支並帶回 st（p1/v1 是 login_check 既有的參數機制，st 只有 32 個十六進位字）
  if (next != null) {
    if (!loggedIn(session)) tbCookieLogin(request, session);
    if (!loggedIn(session)) { response.sendRedirect("/web/login.jsp?backurl=/web/v4sso.jsp&p1=st&v1=" + st); return; }

    // 3. 已登入：在同一個鎖裡取出並移除（一個 st 只簽一張 token；同一個 st 同時來兩次，第二個拿到 null 走下面的失敗頁）；別的視窗的 st 留著
    synchronized (session) {
      LinkedHashMap<String, String> pend = v4tPend(session, System.currentTimeMillis() / 1000L);
      String e = pend.remove(st);
      next = e == null ? null : v4tNext(e.substring(e.indexOf('|') + 1));
      session.setAttribute(V4T_PEND, pend);
    }
  }
  if (next == null) {
    // 找不到這次的 st（超過 30 分鐘、擠出前 5 筆、舊站 session 換了、已被同時的另一個請求用掉）：不簽 token，交給 v4 顯示「登入沒有完成」頁
%><!DOCTYPE html>
<html lang="zh-Hant-TW"><head><meta charset="utf-8"><meta name="robots" content="noindex"><meta name="viewport" content="width=device-width, initial-scale=1"><title>登入沒有完成｜台灣聖經網</title></head>
<body>
<form id="v4sso" method="post" action="/auth/callback"><input type="hidden" name="err" value="pending">
<p>找不到這次登入的紀錄，正在回到新版台灣聖經網…</p><noscript><button type="submit">繼續</button></noscript></form>
<script>document.getElementById('v4sso').submit();</script>
</body></html><%
    return;
  }

  byte[] key = v4tKey();
  String tbt = null;
  if (key != null) {
    ResultSet r = null;
    try {
      r = rsp("select Username, Name, Status from Member where Username = ? limit 1", null, username(session));
      if (r.next() && r.getInt("Status") == 0) {   // 登入後才被停權的帳號不發
        String u = r.getString("Username");
        if (v4tUserOk(u)) tbt = v4tToken(key, u, v4tName(r.getString("Name")), st, next);
      }
    } catch (Exception ex) {
      tbt = null;
    } finally {
      try { if (r != null) { Connection c = r.getStatement().getConnection(); r.close(); c.close(); } } catch (Exception ex2) {}
    }
  }
  if (tbt == null) { response.sendRedirect(V4T_DEFAULT_NEXT); return; }
  // token 只含 base64url 字元與一個點，直接放進 value 安全
%><!DOCTYPE html>
<html lang="zh-Hant-TW"><head><meta charset="utf-8"><meta name="robots" content="noindex"><meta name="viewport" content="width=device-width, initial-scale=1"><title>登入中…｜台灣聖經網</title></head>
<body>
<form id="v4sso" method="post" action="/auth/callback"><input type="hidden" name="tbt" value="<%= tbt %>">
<p>登入完成，正在回到新版台灣聖經網…</p><noscript><button type="submit">繼續</button></noscript></form>
<script>document.getElementById('v4sso').submit();</script>
</body></html>
