// 新版台灣聖經網 v4 預覽：前端互動（沒有外部套件）
'use strict';

/* ── 手機版抽屜（Modern Web Guidance「navigation drawer」，<dialog> 版） ── */
(() => {
  const drawer = document.getElementById('drawer');
  const openBtn = document.getElementById('drawer-open');
  if (!drawer || !openBtn) return;
  const scroller = drawer.querySelector('.Drawer-scroller');
  const sheet = drawer.querySelector('.Drawer-sheet');
  const closeBtn = document.getElementById('drawer-close');

  async function openDrawer() {
    drawer.showModal();
    if (!CSS.supports('scroll-initial-target', 'nearest')) {
      // Firefox／Safari 沒有 scroll-initial-target：先瞬移到關閉位置，等兩個畫格再滑進來
      scroller.scrollTo({ left: scroller.offsetWidth, behavior: 'instant' });
      await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
    }
    scroller.scrollTo({ left: 0, behavior: 'auto' });
  }
  function closeDrawer() {
    // 不在這裡 close()，等 IntersectionObserver 確認面板滑出去才關，滑出動畫才看得到
    scroller.scrollTo({ left: scroller.offsetWidth, behavior: 'auto' });
  }
  const visibleThreshold = 1 / window.innerWidth;
  new IntersectionObserver((entries) => {
    const entry = entries.at(-1);
    if (entry.intersectionRatio < visibleThreshold && drawer.open) {
      drawer.close();
      openBtn.setAttribute('aria-expanded', 'false');
    }
    if (entry.intersectionRatio === 1) openBtn.setAttribute('aria-expanded', 'true');
  }, { root: drawer, threshold: [visibleThreshold, 1] }).observe(sheet);

  if (!CSS.supports('animation-timeline: scroll()')) {
    scroller.addEventListener('scroll', () => {
      drawer.style.setProperty('--drawer-backdrop', 1 - scroller.scrollLeft / sheet.offsetWidth);
    });
  }
  openBtn.addEventListener('click', openDrawer);
  closeBtn.addEventListener('click', closeDrawer);
  drawer.addEventListener('click', (e) => { if (!sheet.contains(e.target)) closeDrawer(); });
  drawer.addEventListener('cancel', (e) => { if (e.cancelable) { e.preventDefault(); closeDrawer(); } });
})();

/* ── 新舊約分頁：選取跟著焦點走 ── */
(() => {
  const list = document.querySelector('.Tabs-list');
  if (!list) return;
  const tabs = [...list.querySelectorAll('[role="tab"]')];
  const panelOf = (tab) => document.querySelector(`[aria-labelledby="${tab.id}"]`);

  function select(tab) {
    for (const t of tabs) {
      const on = t === tab;
      t.ariaSelected = String(on);
      t.toggleAttribute('focusgroupstart', on);
      t.tabIndex = on ? 0 : -1;
      const p = panelOf(t);
      if (on) { p.hidden = false; } else { p.hidden = 'until-found'; }
    }
  }
  list.addEventListener('click', (e) => { const t = e.target.closest('[role="tab"]'); if (t) select(t); });
  list.addEventListener('focusin', (e) => { const t = e.target.closest('[role="tab"]'); if (t) select(t); });
  // 用瀏覽器「在頁面中尋找」找到藏起來的那一頁時，把分頁一起切過去
  for (const t of tabs) panelOf(t).addEventListener('beforematch', () => select(t));

  // focusgroup 目前只有 Chrome／Edge 150 起支援；其他瀏覽器補上左右鍵（roving tabindex）
  if (!Object.hasOwn(HTMLElement.prototype, 'focusGroup')) {
    list.addEventListener('keydown', (e) => {
      const i = tabs.indexOf(document.activeElement);
      if (i < 0) return;
      const next = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
      if (next === undefined) return;
      e.preventDefault();
      tabs[(next + tabs.length) % tabs.length].focus();
    });
  }
})();

/* ── 經卷改了，章數選單跟著換 ── */
(() => {
  const data = document.getElementById('book-data');
  const b = document.getElementById('pick-b');
  const c = document.getElementById('pick-c');
  if (!data || !b || !c) return;
  const max = new Map(JSON.parse(data.textContent).map(([code, , n]) => [code, n]));
  b.addEventListener('change', () => {
    const n = max.get(b.value) || 1;
    c.replaceChildren(...Array.from({ length: n }, (_, i) => new Option(`第 ${i + 1} 章`, String(i + 1))));
  });
})();

/* ── 繼續上次閱讀（未登入用瀏覽器本機記錄，12/22 接會員後改存帳號） ── */
(() => {
  const KEY = 'tbv4.lastRead';
  const here = document.querySelector('[data-last-read]');
  if (here) {
    try { localStorage.setItem(KEY, here.dataset.lastRead); } catch { /* 無痕模式寫不進去就算了 */ }
  }
  const box = document.getElementById('continue');
  if (!box) return;
  let last = null;
  try { last = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch { last = null; }
  if (!last || !/^[A-Z0-9]{3}$/.test(last.b)) return;
  document.getElementById('continue-ref').textContent = last.label;
  const c = Number(last.c) || 1;
  const v = /^[A-Z]{2,4}$/.test(last.v || '') ? last.v : 'UNV';
  // 新目錄頁（box 帶 data-continue="chapter"）連 /chapter/卷/章；/v4/ 預覽頁照舊連 read.php
  document.getElementById('continue-go').href = box.dataset.continue === 'chapter'
    ? `/chapter/${last.b}/${c}${v === 'UNV' ? '' : `?v=${v}`}`
    : `read.php?b=${encodeURIComponent(last.b)}&c=${c}&v=${encodeURIComponent(v)}`;
  box.hidden = false;
})();

/* ── 小工具 ── */
document.addEventListener('change', (e) => {
  if (e.target.matches('select[data-autosubmit]')) e.target.form.requestSubmit();
});
document.addEventListener('click', (e) => {
  const a = e.target.closest('a[aria-disabled="true"]');
  if (a) e.preventDefault();
});
