/* ============================================================
   图片下载去重（首页 / 壁纸墙 / API 页 / random 页 共用）
   - 同一张图：下载进行中连点静默忽略；本次会话已下载过则跳过并轻提示。
   - 唯一标识 = 原图 URL 的 key 参数（MinIO 对象键），四页一致；
     没有 key 时退化为去掉时间戳参数后的路径+查询。
   - 已下载记录存 sessionStorage：同一标签页跨页共享，关掉标签页后重置，
     下次访问仍可重新下载同一张（不会永久禁止）。
   ============================================================ */
(function () {
  'use strict';

  var STORE = 'wp-downloaded-v1';
  var done = [];
  try { done = JSON.parse(sessionStorage.getItem(STORE) || '[]'); } catch (_) {}
  if (!Array.isArray(done)) done = [];
  var seen = Object.create(null);
  done.forEach(function (k) { seen[k] = 1; });
  var busy = Object.create(null);

  function keyOf(url) {
    try {
      var u = new URL(String(url), location.href);
      var k = u.searchParams.get('key');
      if (k) return 'k:' + k;
      ['_', 'ts', 't', 'v'].forEach(function (p) { u.searchParams.delete(p); });
      return 'u:' + u.pathname + u.search;
    } catch (_) {
      return 'u:' + String(url);
    }
  }

  function save(k) {
    if (seen[k]) return;
    seen[k] = 1;
    done.push(k);
    if (done.length > 500) done = done.slice(-500);
    try { sessionStorage.setItem(STORE, JSON.stringify(done)); } catch (_) {}
  }

  /* 轻量提示，不依赖各页 toast，四页通用 */
  function tip(msg) {
    var el = document.getElementById('wp-dl-tip');
    if (!el) {
      el = document.createElement('div');
      el.id = 'wp-dl-tip';
      el.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:2147483647;' +
        'padding:9px 16px;border-radius:10px;background:rgba(24,22,32,.92);color:#fff;' +
        'font:13px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;' +
        'box-shadow:0 6px 24px rgba(0,0,0,.28);pointer-events:none;opacity:0;transition:opacity .2s;';
      document.body.appendChild(el);
    }
    el.textContent = msg;
    el.style.opacity = '1';
    clearTimeout(tip._t);
    tip._t = setTimeout(function () { el.style.opacity = '0'; }, 2100);
  }

  /* 下载一张图。opts: { name, onDone, onSkip, onFail }
     返回 Promise<boolean>：true=真正触发下载，false=跳过/忙/失败 */
  window.WPDownload = async function (url, opts) {
    opts = opts || {};
    if (!url) return false;
    var k = keyOf(url);
    if (busy[k]) return false;                        // 下载中：静默忽略连点
    if (seen[k]) {                                    // 已下载：跳过并提示
      tip('这张图本次已下载过，已跳过');
      if (opts.onSkip) opts.onSkip();
      return false;
    }
    busy[k] = 1;
    try {
      var r = await fetch(url, { cache: 'force-cache' });
      if (!r.ok) throw new Error('HTTP ' + r.status);
      var b = await r.blob();
      var obj = URL.createObjectURL(b);
      var a = document.createElement('a');
      a.href = obj;
      a.download = opts.name || ('wallpaper-' + Date.now() + '.jpg');
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(function () { URL.revokeObjectURL(obj); }, 3000);
      save(k);
      if (opts.onDone) opts.onDone();
      return true;
    } catch (e) {
      if (opts.onFail) opts.onFail(e);                // 各页兜底：新标签打开
      return false;
    } finally {
      delete busy[k];
    }
  };

  window.WPDlTip = tip;
})();
