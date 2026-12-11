<?php
/**
 * 壁纸墙 / 翻页浏览（wall.php）
 *
 * 四种浏览形态，同一份数据：
 *   1) 壁纸墙  —— 瀑布流网格，无限滚动，点开灯箱看大图
 *   2) 翻页    —— 全屏单张，鼠标拖拽 / 滚轮 / 左右键翻页，像翻纸质样册
 *   3) 手风琴  —— 一排竖条，点击哪条哪条横向展开（Expanding flex cards）
 *   4) 视差轮播 —— 3D 层叠卡片 + 背景视差 + 拖拽/自动播放（CodePen TheMOZZARELLA/QwyQGaG）
 *
 * 数据来自 random.php?action=list（服务端已按 seed 稳定打乱，
 * 因此翻页/加载更多不会重复也不会漏图）。
 *
 * 附带能力：
 *   - 相册筛选、横竖屏筛选（写进 URL，可直接分享/收藏）
 *   - 一键下载原图
 *   - 「设为桌面壁纸」（需本机 127.0.0.1:5899 代理在线，按屏幕比例裁好直出）
 */

// 相册清单预热用不上服务端渲染，全部走 AJAX；这里只做一层最小化的安全输出。
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>壁纸墙 · 随机壁纸图库</title>
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<style>
  :root {
    /* —— 视觉规范（深色高级感 · 低饱和紫强调）—— */
    --bg: #090A0E;
    --bg-2: #0d0f14;
    --panel: rgba(20, 23, 30, .78);
    --sb-bg: #11131B;          /* 侧边栏 */
    --nav-bg: rgba(15, 16, 23, .88); /* 顶栏 */
    --hover: #20222E;          /* 悬停 */
    --sel: #29263E;            /* 选中（低饱和紫） */
    --line: rgba(255, 255, 255, .07);
    --line-2: rgba(255, 255, 255, .14);
    --txt: #E7E7EF;
    --muted: #85899B;
    --acc: #9485F5;            /* 低饱和紫强调色 */
    --acc-2: #b9aefb;
    --radius: 12px;
    --shadow: 0 18px 50px rgba(0, 0, 0, .55);
    /* —— 布局尺寸 —— */
    --sb-w: 220px;             /* 侧边栏宽度（展开） */
    --gnav-space: var(--sb-w); /* 内容区左偏移，兼容翻页/轮播视图 */
    --head-h: 72px;            /* 第一层全局导航 */
    --tool-h: 54px;            /* 第二层页面工具栏 */
    --filter-h: 48px;          /* 第三层筛选条 */
  }
  /* 收起态：仅图标，宽度 64px */
  html[data-sb="collapsed"] { --sb-w: 64px; }
  /* 浅色主题（与首页共享 wp-theme-v1，默认深色不变） */
  html[data-theme="light"] {
    --bg: #f3f3f7; --bg-2: #ececf1; --sb-bg: #ffffff;
    --nav-bg: rgba(255,255,255,.9); --panel: rgba(255,255,255,.86);
    --hover: #eeedf5; --sel: #e7e3fa;
    --line: rgba(20,20,40,.09); --line-2: rgba(20,20,40,.16);
    --txt: #1c1d26; --muted: #6b6f80;
    --acc: #6d5bd0; --acc-2: #8b7ae0;
    --shadow: 0 18px 50px rgba(30,25,60,.14);
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html, body { height: 100%; }
  body {
    background: var(--bg);
    color: var(--txt);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif;
    -webkit-font-smoothing: antialiased;
    overscroll-behavior-y: none;
    padding-left: var(--sb-w);
    transition: padding-left .26s cubic-bezier(.4,0,.2,1);
  }
  svg { fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

  /* ============ 左侧可折叠侧边栏 ============ */
  .sb {
    position: fixed; z-index: 45; left: 0; top: 0; bottom: 0;
    width: var(--sb-w);
    background: var(--sb-bg); border-right: 1px solid var(--line);
    display: flex; flex-direction: column;
    transition: width .26s cubic-bezier(.4,0,.2,1);
  }
  .sb-head {
    height: var(--head-h); flex: none; display: flex; align-items: center; gap: 10px;
    padding: 0 15px; border-bottom: 1px solid var(--line); overflow: hidden;
  }
  .sb-logo {
    width: 26px; height: 26px; flex: none; border-radius: 8px;
    display: grid; place-items: center; color: #0b0a12; font-weight: 800; font-size: 13px;
    background: linear-gradient(135deg, var(--acc), var(--acc-2));
  }
  .sb-brand { font-size: 13.5px; font-weight: 700; letter-spacing: .2px; white-space: nowrap; }
  .sb-toggle {
    margin-left: auto; width: 26px; height: 26px; flex: none; border-radius: 7px;
    display: grid; place-items: center; color: var(--muted); font-size: 15px; transition: .18s;
  }
  .sb-toggle:hover { background: var(--hover); color: var(--txt); }
  .sb-body { flex: 1; min-height: 0; overflow-y: auto; overflow-x: hidden; padding: 12px 10px 20px; scrollbar-width: thin; scrollbar-color: var(--line-2) transparent; }
  .sb-body::-webkit-scrollbar, .sb-catlist::-webkit-scrollbar { width: 6px; }
  .sb-body::-webkit-scrollbar-thumb, .sb-catlist::-webkit-scrollbar-thumb { background: var(--line-2); border-radius: 6px; }
  .sb-group { margin-bottom: 16px; }
  .sb-cap {
    display: flex; align-items: center; gap: 5px; width: 100%;
    padding: 0 9px; margin-bottom: 6px; font-size: 10.5px; font-weight: 600;
    letter-spacing: .09em; color: var(--muted); opacity: .72; text-transform: uppercase;
    user-select: none; white-space: nowrap;
  }
  .sb-cap .cap-lbl { flex: 1; text-align: left; }
  .sb-cap .cap-chev { font-size: 10px; transition: transform .2s; }
  .sb-cap[aria-expanded="false"] .cap-chev { transform: rotate(-90deg); }
  .sb-cap.collapsible { cursor: pointer; border-radius: 6px; }
  .sb-cap.collapsible:hover { color: var(--txt); opacity: 1; }
  /* API 风格：整行胶囊菜单项（48px 全圆角），选中=浅底+高亮文字 */
  .sb-item {
    position: relative; display: flex; align-items: center; gap: 11px;
    width: calc(100% - 6px); height: 40px; padding: 0 14px; margin: 0 3px 3px;
    border-radius: 48px; color: var(--muted); font-size: 13px; text-align: left;
    transition: background .18s ease, color .18s ease; white-space: nowrap;
  }
  .sb-item svg { width: 18px; height: 18px; flex: none; pointer-events: none; }
  .sb-item .lbl { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; }
  .sb-item .n { font-size: 11px; opacity: .55; flex: none; }
  .sb-item:focus-visible { outline: 2px solid var(--acc); outline-offset: 1px; }
  @media (hover: hover) { .sb-item:hover { background: var(--hover); color: var(--acc-2); } }
  .sb-item[aria-selected="true"] { background: var(--sel); color: var(--acc-2); font-weight: 600; }
  .sb-item[aria-selected="true"] svg { color: var(--acc); }
  .sb-search {
    display: flex; align-items: center; gap: 7px; height: 32px; margin: 0 4px 8px;
    padding: 0 10px; border-radius: 8px; background: rgba(255,255,255,.04);
    border: 1px solid var(--line); color: var(--muted);
  }
  .sb-search svg { width: 14px; height: 14px; flex: none; }
  .sb-search input {
    flex: 1; min-width: 0; background: none; border: none; outline: none;
    color: var(--txt); font-size: 12.5px;
  }
  .sb-search input::placeholder { color: var(--muted); opacity: .7; }
  .sb-catlist { max-height: min(38vh, 330px); overflow-y: auto; overflow-x: hidden; scrollbar-width: thin; scrollbar-color: var(--line-2) transparent; }
  /* 收起态：隐藏文字/计数/分组操作，只留图标 */
  html[data-sb="collapsed"] .sb-brand,
  html[data-sb="collapsed"] .sb-item .lbl,
  html[data-sb="collapsed"] .sb-item .n,
  html[data-sb="collapsed"] .sb-cap .cap-lbl,
  html[data-sb="collapsed"] .sb-cap .cap-chev,
  html[data-sb="collapsed"] .sb-search { display: none; }
  html[data-sb="collapsed"] .sb-head { padding: 0 19px; }
  html[data-sb="collapsed"] .sb-logo { display: none; }
  html[data-sb="collapsed"] .sb-toggle { margin: 0; }
  html[data-sb="collapsed"] .sb-body { padding: 12px 10px; }
  html[data-sb="collapsed"] .sb-item { justify-content: center; padding: 0; }
  html[data-sb="collapsed"] .sb-item[aria-selected="true"]::before { top: 8px; bottom: 8px; }
  html[data-sb="collapsed"] .sb-cap { justify-content: center; padding: 0; height: 10px; }
  html[data-sb="collapsed"] .sb-group + .sb-group { border-top: 1px solid var(--line); padding-top: 12px; }
  html[data-sb="collapsed"] .sb-catlist { max-height: none; }
  /* Tooltip：仅在收起态显示 */
  .sb-tip {
    position: fixed; z-index: 46; left: 0; top: 0;
    padding: 7px 11px; border-radius: 9px; background: var(--hover);
    color: var(--txt); border: 1px solid var(--line-2); box-shadow: var(--shadow);
    white-space: nowrap; font-size: 12px; font-weight: 600;
    opacity: 0; pointer-events: none; transform: translateX(-6px);
    transition: opacity .16s ease, transform .16s ease;
  }
  .sb-tip.on { opacity: 1; transform: translateX(0); }
  .sb-tip .n { opacity: .55; margin-left: 6px; font-size: 11px; }
  .sb-scrim { display: none; }

  /* 背景极淡光晕（避免纯黑死板，不过度发光） */
  body::before {
    content: ''; position: fixed; inset: 0; pointer-events: none; z-index: 0;
    background: radial-gradient(55% 40% at 10% 0%, rgba(148,133,245,.07), transparent 62%);
  }
  button { font: inherit; color: inherit; background: none; border: none; cursor: pointer; }
  a { color: var(--acc); text-decoration: none; }

  /* ============ 第一层：全局导航（API 风格顶栏） ============ */
  .topbar {
    position: sticky; top: 0; z-index: 40;
    height: var(--head-h);
    display: flex; align-items: center; gap: 18px;
    padding: 0 clamp(18px, 4.5vw, 64px);
    background: var(--nav-bg);
    backdrop-filter: blur(16px) saturate(1.2);
    -webkit-backdrop-filter: blur(16px) saturate(1.2);
    border-bottom: 1px solid var(--line);
  }
  /* ☰ 菜单按钮：桌面折叠侧栏 / 移动开抽屉 */
  .menu-btn { display: grid; place-items: center; flex: none; width: 34px; height: 34px; border-radius: 8px; color: var(--txt); transition: .18s; }
  .menu-btn:hover { background: var(--hover); color: var(--acc-2); }
  .menu-btn svg { width: 20px; height: 20px; }
  /* ← 返回首页 */
  .nav-link { font-size: 13px; color: var(--muted); white-space: nowrap; transition: .18s; flex: none; }
  .nav-link:hover { color: var(--acc-2); }
  /* 搜索框：灰底输入 + 实心圆角按钮（API 风格） */
  .nav-search { width: 100%; max-width: 360px; }
  .nav-search-input { display: flex; align-items: center; height: 34px; border-radius: 999px; }
  .nav-search-input input {
    flex: 1; min-width: 0; height: 100%; padding: 0 15px; border: none; outline: none;
    background: var(--hover); color: var(--txt); font-size: 12.5px;
    border-radius: 999px 0 0 999px;
  }
  .nav-search-input input::placeholder { color: var(--muted); }
  .nav-search-input button {
    width: 38px; height: 100%; flex: none; display: grid; place-items: center;
    background: var(--acc); color: #0b0a12; border-radius: 0 999px 999px 0; transition: .18s;
  }
  .nav-search-input button:hover { background: var(--acc-2); }
  .nav-search-input button svg { width: 16px; height: 16px; }
  .spacer { flex: 1; }
  /* 服务徽章 */
  .api-badge {
    display: inline-flex; align-items: center; gap: 6px; flex: none;
    font-size: 11.5px; font-weight: 600; color: var(--acc-2);
    background: var(--sel); padding: 6px 12px; border-radius: 999px; white-space: nowrap;
  }
  /* 主题开关：与首页同款 .tt-container SVG 动画开关 */
  .topbar .tt { flex: none; }
  .tt { position: relative; display: inline-block; width: 48px; line-height: 0; cursor: pointer; -webkit-tap-highlight-color: transparent; vertical-align: middle; }
  .tt-input { position: absolute; opacity: 0; width: 0; height: 0; }
  .tt-svg { display: block; width: 100%; height: auto; overflow: visible; }
  .tt-container, .tt-patches, .tt-stars, .tt-button, .tt-sun, .tt-moon, .tt-cloud {
    transition-property: all; transition-timing-function: cubic-bezier(.4, 0, .2, 1); transition-duration: .25s;
  }
  .tt-input:checked + .tt-svg .tt-container { fill: #4a4258; }
  .tt-input:checked + .tt-svg .tt-button { transform: translate(28px, 2.333px); }
  .tt-sun { opacity: 1; }
  .tt-input:checked + .tt-svg .tt-sun { opacity: 0; }
  .tt-moon { opacity: 0; }
  .tt-input:checked + .tt-svg .tt-moon { opacity: 1; }
  .tt-cloud { opacity: 1; }
  .tt-input:checked + .tt-svg .tt-cloud { opacity: 0; }
  .tt-stars { opacity: 0; }
  .tt-input:checked + .tt-svg .tt-stars { opacity: 1; }
  .tt-input:focus-visible + .tt-svg { outline: 2px solid var(--acc-2); outline-offset: 6px; border-radius: 999px; }
  @media (max-width: 820px) { .tt { width: 40px; } }
  /* 头像 */
  .profile { flex: none; display: grid; place-items: center; }
  .avatar {
    width: 34px; height: 34px; border-radius: 50%; display: grid; place-items: center;
    background: linear-gradient(135deg, var(--acc), var(--acc-2)); color: #0b0a12;
    font-weight: 800; font-size: 13px; transition: .18s;
  }
  .profile:hover .avatar { filter: brightness(1.12); }
  .gnav-list, .brand, .gnav-sep { display: none; }
  @media (max-width: 620px) { .api-badge, .nav-link { display: none; } }

  /* ============ 第二层：页面工具栏 ============ */
  .toolbar {
    position: sticky; top: var(--head-h); z-index: 39;
    min-height: var(--tool-h);
    display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
    padding: 8px clamp(14px, 3vw, 30px);
    background: var(--nav-bg);
    backdrop-filter: blur(16px) saturate(1.2);
    -webkit-backdrop-filter: blur(16px) saturate(1.2);
    border-bottom: 1px solid var(--line);
  }
  .tb-title { display: flex; flex-direction: column; gap: 1px; }
  .tb-title h1 { font-size: 15px; font-weight: 700; letter-spacing: .2px; }
  .tb-crumb { font-size: 11px; color: var(--muted); }
  .tb-search {
    display: flex; align-items: center; gap: 6px; height: 32px;
    padding: 0 10px; border-radius: 8px; border: 1px solid var(--line);
    background: rgba(255,255,255,.035); color: var(--muted); transition: .18s;
  }
  .tb-search:focus-within { border-color: var(--acc); background: rgba(255,255,255,.06); }
  .tb-search svg { width: 14px; height: 14px; flex: none; }
  .tb-search input { width: 110px; background: none; border: none; outline: none; color: var(--txt); font-size: 12.5px; transition: width .2s; }
  .tb-search input::placeholder { color: var(--muted); opacity: .7; }
  .tb-search input:focus { width: 170px; }
  .tb-tools { display: flex; align-items: center; gap: 8px; margin-left: auto; }
  .tb-group { display: flex; align-items: center; gap: 2px; padding: 3px; border-radius: 9px; background: rgba(255,255,255,.04); border: 1px solid var(--line); }
  .tb-group button {
    min-width: 30px; height: 26px; padding: 0 8px; border-radius: 6px;
    display: grid; place-items: center; font-size: 12px; color: var(--muted); transition: .18s;
  }
  .tb-group button svg { width: 15px; height: 15px; }
  .tb-group button:hover { color: var(--txt); background: var(--hover); }
  .tb-group button.on { color: var(--txt); background: var(--sel); }
  .tb-group button.on svg { color: var(--acc-2); }
  .count { font-size: 12px; color: var(--muted); white-space: nowrap; flex: none; }
  .count b { color: var(--txt); font-weight: 600; }
  .icon-btn { width: 32px; height: 32px; display: grid; place-items: center; border-radius: 8px; border: 1px solid var(--line); color: var(--muted); transition: .18s; flex: none; font-size: 14px; }
  .icon-btn:hover { color: var(--txt); border-color: var(--line-2); background: var(--hover); }

  /* ============ 第三层：筛选操作区 ============ */
  .filters {
    position: sticky; top: calc(var(--head-h) + var(--tool-h)); z-index: 38;
    min-height: var(--filter-h);
    display: flex; align-items: center; gap: 10px;
    padding: 7px clamp(14px, 3vw, 30px);
    background: var(--nav-bg);
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
    border-bottom: 1px solid var(--line);
  }
  .filter-label { font-size: 11px; color: var(--muted); opacity: .7; letter-spacing: .06em; text-transform: uppercase; flex: none; }
  .seg { display: flex; gap: 3px; padding: 3px; border-radius: 9px; background: rgba(255,255,255,.04); border: 1px solid var(--line); flex: none; }
  .seg button { display: inline-flex; align-items: center; gap: 5px; padding: 5px 12px; font-size: 12.5px; color: var(--muted); border-radius: 6px; transition: .18s; white-space: nowrap; }
  .seg button svg { width: 13px; height: 13px; }
  .seg button:hover { color: var(--txt); background: var(--hover); }
  .seg button.on { color: var(--txt); background: var(--sel); font-weight: 600; }
  .seg button.on svg { color: var(--acc-2); }

  /* ---------------- 壁纸墙 ---------------- */
  #wallView { position: relative; z-index: 1; padding: 18px clamp(14px, 3vw, 30px) 70px; }
  .grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(228px, 1fr));
    grid-auto-rows: 4px;
    gap: 14px;
  }
  @media (max-width: 560px) { .grid { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; } }

  /* ============ 响应式：移动端抽屉导航 ============ */
  @media (max-width: 860px) {
    :root { --sb-w: 0px; }
    html[data-sb="collapsed"] { --sb-w: 0px; }
    .sb { width: 220px; transform: translateX(-100%); transition: transform .26s cubic-bezier(.4,0,.2,1); box-shadow: none; }
    html[data-sb="collapsed"] .sb { width: 220px; }
    html.sb-drawer-open .sb { transform: translateX(0); box-shadow: 12px 0 50px rgba(0,0,0,.6); }
    /* 抽屉里始终按展开态显示文字 */
    html[data-sb="collapsed"] .sb-brand, html[data-sb="collapsed"] .sb-item .lbl,
    html[data-sb="collapsed"] .sb-item .n, html[data-sb="collapsed"] .sb-cap .cap-lbl,
    html[data-sb="collapsed"] .sb-cap .cap-chev, html[data-sb="collapsed"] .sb-search { display: revert; }
    html[data-sb="collapsed"] .sb-head { padding: 0 15px; }
    html[data-sb="collapsed"] .sb-logo { display: grid; }
    html[data-sb="collapsed"] .sb-toggle { margin-left: auto; }
    html[data-sb="collapsed"] .sb-item { justify-content: flex-start; padding: 0 10px; }
    html[data-sb="collapsed"] .sb-cap { justify-content: flex-start; padding: 0 9px; height: auto; }
    html[data-sb="collapsed"] .sb-catlist { max-height: min(38vh, 330px); }
    .sb-scrim { display: block; position: fixed; inset: 0; z-index: 44; background: rgba(0,0,0,.55); opacity: 0; pointer-events: none; transition: opacity .26s; }
    .sb-scrim.on { opacity: 1; pointer-events: auto; }
    .menu-btn { display: grid; }
    .nav-search { max-width: none; }
  }
  @media (max-width: 620px) {
    .toolbar { gap: 8px; }
    .tb-title { width: 100%; flex-direction: row; align-items: baseline; gap: 8px; }
    .tb-tools { margin-left: 0; width: 100%; justify-content: space-between; flex-wrap: wrap; }
    .filter-label { display: none; }
  }
  /* 搜索已上移到顶栏，工具栏不再重复显示（元素保留供 JS 同步） */
  .tb-search { display: none; }

  .tile {
    position: relative; overflow: hidden; border-radius: 12px;
    background: #14171e; cursor: zoom-in;
    border: 1px solid rgba(255,255,255,.05);
    animation: tileIn .5s cubic-bezier(.2,.7,.3,1) both;
    contain: layout paint;
  }
  @keyframes tileIn { from { opacity: 0; transform: translateY(14px) scale(.98); } to { opacity: 1; transform: none; } }
  .tile img {
    width: 100%; height: 100%; display: block; object-fit: cover;
    opacity: 0; transition: opacity .5s ease, transform .6s cubic-bezier(.2,.7,.3,1), filter .4s;
    transform: scale(1.01);
  }
  .tile img.loaded { opacity: 1; }
  @media (hover: hover) {
    .tile:hover img { transform: scale(1.055); filter: brightness(.9); }
  }
  .tile::after { /* hover 暗角，让文字可读 */
    content: ''; position: absolute; inset: 0; pointer-events: none;
    background: linear-gradient(180deg, transparent 45%, rgba(0,0,0,.72) 100%);
    opacity: 0; transition: opacity .3s;
  }
  @media (hover: hover) { .tile:hover::after { opacity: 1; } }
  .tile figcaption {
    position: absolute; left: 12px; right: 12px; bottom: 11px; z-index: 2;
    display: flex; align-items: baseline; gap: 8px;
    font-size: 11.5px; color: rgba(255,255,255,.92);
    text-shadow: 0 1px 6px rgba(0,0,0,.7);
    opacity: 0; transform: translateY(6px); transition: .3s;
  }
  @media (hover: hover) { .tile:hover figcaption { opacity: 1; transform: none; } }
  .tile figcaption b { font-weight: 600; letter-spacing: .2px; }
  .tile figcaption span { color: rgba(255,255,255,.62); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .quick { position: absolute; right: 9px; top: 9px; z-index: 3; display: flex; gap: 6px; opacity: 0; transform: translateY(-5px); transition: .28s; }
  @media (hover: hover) { .tile:hover .quick { opacity: 1; transform: none; } }
  .quick button {
    width: 30px; height: 30px; display: grid; place-items: center; border-radius: 9px;
    background: rgba(10,12,16,.62); border: 1px solid rgba(255,255,255,.16);
    color: #fff; font-size: 13px; backdrop-filter: blur(8px); transition: .18s;
  }
  .quick button:hover { background: rgba(122,162,255,.9); border-color: transparent; }

  /* 骨架屏 */
  .tile.skel { cursor: default; animation: none; }
  .tile.skel::before {
    content: ''; position: absolute; inset: 0;
    background: linear-gradient(100deg, #14171e 20%, #1c2029 42%, #14171e 64%);
    background-size: 220% 100%;
    animation: shimmer 1.5s linear infinite;
  }
  @keyframes shimmer { from { background-position: 140% 0; } to { background-position: -40% 0; } }

  .feed-end { text-align: center; color: var(--muted); font-size: 13px; padding: 26px 0 6px; display: flex; align-items: center; justify-content: center; gap: 9px; }

  /* From Uiverse.io by fanishah - https://uiverse.io/fanishah/dull-vampirebat-56
     MIT License, Copyright (c) fanishah (fattah)
     原版是整屏绝对居中（.loader 带 top/left 50% + translate），这里改成行内 flex，
     否则会脱离加载提示跑到页面中央；柱子按 10×70 等比缩到 4×28 适配提示行高度。
     8 根依次延迟 0.1~0.8s、scaleY(.1→1→.1)、红→黄绿→透明的关键帧与时长全部保持原样。
     原类名 .loader / .bar / .barN 太通用，统一加 wpldr 前缀作用域化。 */
  .wpldr { display: inline-flex; align-items: flex-end; gap: 3px; height: 28px; }
  .wpldr i {
    width: 4px; height: 28px; display: block;
    background: hsl(0, 100%, 50%);
    transform-origin: bottom center;
    border-top-right-radius: 8px;
    border-top-left-radius: 8px;
    animation: wpldrPulse 1.2s linear infinite;
  }
  .wpldr i:nth-child(1) { animation-delay: .1s; }
  .wpldr i:nth-child(2) { animation-delay: .2s; }
  .wpldr i:nth-child(3) { animation-delay: .3s; }
  .wpldr i:nth-child(4) { animation-delay: .4s; }
  .wpldr i:nth-child(5) { animation-delay: .5s; }
  .wpldr i:nth-child(6) { animation-delay: .6s; }
  .wpldr i:nth-child(7) { animation-delay: .7s; }
  .wpldr i:nth-child(8) { animation-delay: .8s; }
  @keyframes wpldrPulse {
    0%   { transform: scaleY(.1); }
    50%  { transform: scaleY(1); background: yellowgreen; }
    100% { transform: scaleY(.1); background: transparent; }
  }
  @media (prefers-reduced-motion: reduce) {
    .wpldr i { animation: none; transform: scaleY(.35); opacity: .6; }
  }

  .empty { text-align: center; padding: 90px 20px; color: var(--muted); }
  .empty h3 { color: var(--txt); font-size: 16px; margin-bottom: 8px; }

  /* ---------------- 翻页模式 ---------------- */
  #flipView { position: fixed; inset: 0; left: var(--gnav-space); z-index: 20; display: none; padding-top: 0; }
  #flipView.on { display: block; }
  .stage {
    /* top/bottom 由 JS 按顶栏 + 筛选条 + 底部信息条的实际高度算出，保证图片不被遮挡 */
    position: absolute; left: 0; right: 0; top: 96px; bottom: 116px;
    display: grid; place-items: center;
    perspective: 2000px; perspective-origin: 50% 45%;
    touch-action: pan-y;
    cursor: grab;
  }
  .stage.grabbing { cursor: grabbing; }
  .glow {
    position: absolute; inset: -120px; z-index: 0;
    background-size: cover; background-position: center;
    filter: blur(46px) saturate(1.2) brightness(.62);
    opacity: .8; transform: scale(1.06);
    transition: background-image .45s, opacity .45s;
    pointer-events: none;
  }
  .page {
    position: absolute;
    border-radius: 10px;
    overflow: hidden;
    transform-style: preserve-3d;
    will-change: transform, opacity;
    box-shadow: 0 30px 70px rgba(0,0,0,.7);
    background: #0e1015;
  }
  .page img { width: 100%; height: 100%; object-fit: cover; display: block; user-select: none; -webkit-user-drag: none; }
  .page.under { z-index: 1; }
  .page.top { z-index: 2; }
  .page.top .shade {
    position: absolute; inset: 0; pointer-events: none; opacity: 0;
    background: linear-gradient(90deg, rgba(0,0,0,.72), rgba(0,0,0,.18) 45%, rgba(0,0,0,0));
  }
  /* 纸张侧边的厚度感 */
  .page.top::after {
    content: ''; position: absolute; top: 0; right: 0; bottom: 0; width: 26px;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,.10));
    opacity: .0; transition: opacity .3s; pointer-events: none;
  }

  .navbtn {
    position: absolute; top: 50%; transform: translateY(-50%); z-index: 12;
    width: 46px; height: 46px; display: grid; place-items: center;
    border-radius: 50%; font-size: 22px; line-height: 1;
    background: rgba(16,19,25,.55); border: 1px solid rgba(255,255,255,.12);
    color: rgba(255,255,255,.85); backdrop-filter: blur(10px);
    transition: .2s; opacity: .55;
  }
  .navbtn:hover { opacity: 1; background: var(--txt); color: var(--bg); border-color: var(--txt); }
  .navbtn.prev { left: clamp(10px, 2.4vw, 34px); }
  .navbtn.next { right: clamp(10px, 2.4vw, 34px); }

  .flip-hud {
    position: absolute; left: 0; right: 0; bottom: 0; z-index: 12;
    display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
    padding: 16px clamp(14px, 3vw, 32px) calc(16px + env(safe-area-inset-bottom));
    background: linear-gradient(0deg, rgba(6,7,10,.95), rgba(6,7,10,.6) 60%, transparent);
  }
  .flip-meta { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
  .flip-meta b { font-size: 14px; font-weight: 600; }
  .flip-meta span { font-size: 12px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .hud-acts { display: flex; gap: 8px; margin-left: auto; flex-wrap: wrap; }
  .pill {
    display: inline-flex; align-items: center; gap: 7px;
    padding: 8px 14px; font-size: 13px; border-radius: 999px;
    border: 1px solid var(--line-2); color: var(--txt);
    background: rgba(255,255,255,.05); transition: .18s; white-space: nowrap;
  }
  .pill:hover { background: rgba(255,255,255,.12); }
  .pill.primary { background: var(--txt); color: var(--bg); border-color: var(--txt); font-weight: 700; }
  .pill.primary:hover { background: transparent; color: var(--txt); }
  .pill[disabled] { opacity: .4; cursor: not-allowed; }
  .progress { position: absolute; left: 0; right: 0; bottom: 0; height: 2px; background: rgba(255,255,255,.07); z-index: 13; }
  .progress i { display: block; height: 100%; width: 0; background: var(--txt); transition: width .35s ease; }
  .flip-hint {
    position: absolute; left: 50%; top: calc(var(--head-h) + var(--tool-h) + var(--filter-h) + 8px); transform: translateX(-50%); z-index: 12;
    font-size: 12.5px; color: rgba(255,255,255,.6); background: rgba(10,12,16,.5);
    padding: 7px 14px; border-radius: 999px; border: 1px solid var(--line);
    backdrop-filter: blur(8px); transition: opacity .5s; pointer-events: none;
  }

  /* ---------------- 灯箱 ---------------- */
  .lightbox {
    position: fixed; inset: 0; z-index: 60; display: none;
    background: rgba(5,6,9,.94); backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
  }
  .lightbox.on { display: block; animation: fadeIn .22s ease; }
  @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
  .lb-stage { position: absolute; inset: 0; display: grid; place-items: center; padding: clamp(50px, 7vh, 90px) clamp(16px, 5vw, 90px); }
  .lb-stage img { max-width: 100%; max-height: 100%; object-fit: contain; border-radius: 8px; box-shadow: var(--shadow); animation: pop .3s cubic-bezier(.2,.8,.3,1); }
  @keyframes pop { from { opacity: 0; transform: scale(.97); } to { opacity: 1; transform: none; } }
  .lb-close { position: absolute; top: 16px; right: 18px; z-index: 3; width: 38px; height: 38px; border-radius: 50%; display: grid; place-items: center; border: 1px solid var(--line-2); background: rgba(255,255,255,.06); font-size: 18px; }
  .lb-close:hover { background: rgba(255,255,255,.16); }
  .lb-bar { position: absolute; left: 0; right: 0; bottom: 0; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 14px clamp(16px, 4vw, 30px) calc(14px + env(safe-area-inset-bottom)); background: linear-gradient(0deg, rgba(5,6,9,.95), transparent); }
  .lb-info { font-size: 13px; color: var(--muted); }
  .lb-info b { color: var(--txt); font-weight: 600; }
  .lb-nav { position: absolute; top: 50%; transform: translateY(-50%); z-index: 3; width: 44px; height: 44px; border-radius: 50%; display: grid; place-items: center; background: rgba(16,19,25,.6); border: 1px solid var(--line-2); font-size: 20px; }
  .lb-nav:hover { background: var(--txt); color: var(--bg); }
  .lb-nav.prev { left: 12px; }
  .lb-nav.next { right: 12px; }

  /* ---------------- 提示条 ---------------- */
  .toast {
    position: fixed; left: 50%; bottom: 34px; transform: translate(-50%, 20px); z-index: 90;
    padding: 11px 20px; border-radius: 999px; font-size: 13.5px;
    background: rgba(20,23,30,.96); border: 1px solid var(--line-2);
    box-shadow: 0 12px 40px rgba(0,0,0,.6);
    opacity: 0; pointer-events: none; transition: .3s;
  }
  .toast.on { opacity: 1; transform: translate(-50%, 0); }
  .toast.ok { border-color: rgba(74,222,128,.5); }
  .toast.err { border-color: rgba(252,165,165,.5); }

  ::-webkit-scrollbar { width: 10px; height: 10px; }
  ::-webkit-scrollbar-thumb { background: rgba(255,255,255,.14); border-radius: 10px; }
  ::-webkit-scrollbar-track { background: transparent; }

  /* ---------------- 手风琴（Expanding flex cards） ---------------- */
  #cardsView { display: none; }
  #cardsView.on { display: block; animation: cardsIn .45s cubic-bezier(.2,.7,.3,1); }
  @keyframes cardsIn { from { opacity: 0; transform: translateY(12px); } }

  /* ---------------- 视差轮播（Parallax Carousel，作用域 mza-） ----------------
     From CodePen TheMOZZARELLA/QwyQGaG — 3D 层叠卡片 + 背景视差 + 鼠标倾斜。
     配色映射到本站变量，仅保留纯展示层；数据由 wall.php 的 S.items 提供。 */
  #carouselView { display: none; position: fixed; inset: 0; left: var(--gnav-space); z-index: 20; background: var(--bg); overflow: hidden; }
  #carouselView.on { display: block; animation: cardsIn .45s cubic-bezier(.2,.7,.3,1); }
  /* 当前壁纸虚化作背景：换张时交叉淡入，不用 backdrop-filter，避免大面积重绘 */
  .mzaBackdrop {
    position: absolute; inset: -80px; z-index: 0; pointer-events: none;
    background-size: cover; background-position: center;
    filter: blur(58px) saturate(1.25) brightness(.46);
    transform: translate3d(var(--mzaBgX,0px), var(--mzaBgY,0px), 0) scale(1.12);
    opacity: 0; transition: opacity .8s ease;
  }
  .mzaBackdrop.on { opacity: .9; }
  .mzaBackdrop::after {
    content: ''; position: absolute; inset: 0;
    background: linear-gradient(180deg, rgba(8,9,12,.3), rgba(8,9,12,.62));
  }
  :root {
    --mzaC-fg: var(--txt);
    --mzaC-accent: #9ef7d2;
    --mzaC-accent2: var(--acc);
    --mzaC-glass: rgba(255,255,255,.06);
    --mzaC-slideW: min(88%, 880px);   /* 容器百分比：自动扣掉左侧导航占位 */
    --mzaPagH: 64px;
    --mzaCardH: clamp(300px, 60vh, 600px);
    --mza-top: 125px;   /* 顶栏+筛选条占位，JS 按实际高度覆盖，避免遮住卡片标题 */
  }
  .mzaCarousel {
    position: relative; height: 100vh; max-width: 100vw; margin: 0 auto;
    padding: var(--mza-top) 18px 0; overflow: hidden; contain: layout paint; touch-action: none;
  }
  .mzaCarousel-viewport { position: relative; outline: none; overflow: hidden; height: 100%; }
  .mzaCarousel-track {
    position: relative;
    height: calc(100% - var(--mzaPagH) - max(env(safe-area-inset-bottom), 12px) - 46px);
    transform-style: preserve-3d; perspective: 1200px; overflow: hidden;
  }
  .mzaCarousel-slide {
    position: absolute; top: calc(50% + 5px); left: 50%;
    width: var(--mzaC-slideW); height: min(var(--mzaCardH), calc(100% - 50px));
    transform-style: preserve-3d; display: grid; place-items: center;
    border-radius: 22px; overflow: hidden; will-change: transform, filter;
  }
  .mzaCard {
    position: relative; width: 100%; height: 100%; border-radius: inherit; overflow: hidden;
    background: var(--mzaC-glass); box-shadow: 0 20px 50px rgba(0,0,0,.45);
    backdrop-filter: saturate(120%) blur(4px); -webkit-backdrop-filter: saturate(120%) blur(4px);
    transform: translateZ(0); cursor: grab;
  }
  .mzaCard:active { cursor: grabbing; }
  .mzaCard::before {
    content: ''; position: absolute; inset: -2%;
    background-image: var(--mzaCard-bg); background-size: cover; background-position: center;
    filter: contrast(1.02) saturate(1.08) brightness(.9);
    transform: translateZ(-60px) scale(1.18) translate3d(var(--mzaParBgX,0px),var(--mzaParBgY,0px),0);
    transition: transform 800ms cubic-bezier(.2,.7,0,1), filter 800ms cubic-bezier(.2,.7,0,1);
  }
  .mzaCard::after {
    content: ''; position: absolute; inset: 0;
    background: linear-gradient(180deg, rgba(0,0,0,.25), rgba(0,0,0,.5) 48%, rgba(0,0,0,.32));
  }
  .mzaCard-head { position: absolute; inset: 20px auto auto 20px; z-index: 2; }
  .mzaCard-title {
    margin: 0; font-weight: 800; letter-spacing: .2px;
    font-size: clamp(20px, 3.1vw, 34px); text-shadow: 2px 2px 15px rgba(0,0,0,.6); line-height: 1.1;
  }
  .mzaCard-kicker {
    margin: .5rem 0 0; color: var(--mzaC-accent);
    font-size: clamp(12px, 1.7vw, 14px); font-weight: 600; text-shadow: 1px 1px 10px rgba(0,0,0,.6);
  }
  .mzaCard-meta {
    position: absolute; inset: auto 20px 22px 20px; z-index: 2;
    display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
  }
  .mzaCard-meta .mza-spacer { flex: 1; }
  .mzaBtn {
    appearance: none; border: 1px solid var(--txt); border-radius: 999px;
    padding: 12px 20px; font-weight: 700; color: var(--bg);
    background: var(--txt); cursor: pointer;
    transition: transform .2s ease, background .2s ease, color .2s ease;
  }
  .mzaBtn:hover { background: transparent; color: var(--txt); }
  .mzaBtn.ghost { background: transparent; color: var(--txt); border-color: var(--line-2); }
  .mzaBtn.ghost:hover { background: rgba(255,255,255,.14); }
  .mzaBtn:active { transform: translateY(1px); }
  .mzaCarousel-controls { position: absolute; inset: 0; display: flex; align-items: center; justify-content: space-between; pointer-events: none; }
  .mzaCarousel-prev, .mzaCarousel-next {
    pointer-events: auto; width: 44px; height: 44px; border-radius: 50%; border: 0;
    background: rgba(255,255,255,.08); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px);
    color: var(--txt); font-size: 22px; display: grid; place-items: center; cursor: pointer;
    transition: background .2s ease, transform .2s ease;
  }
  .mzaCarousel-prev { margin-left: 6px; }
  .mzaCarousel-next { margin-right: 6px; }
  .mzaCarousel-prev:hover, .mzaCarousel-next:hover { background: rgba(255,255,255,.16); }
  .mzaCarousel-prev:active, .mzaCarousel-next:active { transform: scale(.98); }
  .mzaCarousel-pagination {
    position: absolute; left: 0; right: 0; bottom: max(58px, calc(env(safe-area-inset-bottom) + 46px));
    display: flex; gap: 8px; justify-content: center; align-items: center;
    pointer-events: auto; flex-wrap: wrap; max-width: 90vw; margin: 0 auto;
  }
  .mzaCarousel-dot {
    width: 11px; height: 11px; border-radius: 999px; background: rgba(255,255,255,.25);
    border: 0; cursor: pointer; transition: transform .2s ease, background .2s ease;
  }
  .mzaCarousel-dot[aria-selected="true"] {
    background: var(--txt); transform: scale(1.35);
  }
  .mzaCarousel-progress {
    position: absolute; left: 0; right: 0; bottom: 0; height: 3px;
    background: rgba(255,255,255,.08); z-index: 2; overflow: hidden;
  }
  .mzaCarousel-progressBar {
    display: block; height: 100%; width: 100%; transform-origin: left; transform: scaleX(0);
    will-change: transform; background: var(--txt);
  }
  .mzaCarousel-slide[data-state="active"] .mzaCard::before { filter: contrast(1.06) saturate(1.12) brightness(1.02); }
  .mzaCarousel-slide[data-state="active"] .mzaCard {
    box-shadow: 0 30px 70px rgba(0,0,0,.55), 0 0 0 1px rgba(255,255,255,.05) inset;
  }
  .mzaPar-1 { will-change: transform; transition: transform 500ms cubic-bezier(.2,.7,0,1); transform: translate3d(calc(var(--mzaParX,0px)*.35),calc(var(--mzaParY,0px)*.35),0); }
  .mzaPar-2 { will-change: transform; transition: transform 500ms cubic-bezier(.2,.7,0,1); transform: translate3d(calc(var(--mzaParX,0px)*.25),calc(var(--mzaParY,0px)*.25),0); }
  .mza-hud {
    position: absolute; left: 0; right: 0; bottom: max(8px, env(safe-area-inset-bottom));
    z-index: 21; display: flex; align-items: center; justify-content: center; gap: 10px; flex-wrap: wrap;
  }
  .mza-hint { font-size: 12px; color: var(--muted); }
  @media (max-width: 1000px) { :root { --mzaC-slideW: min(92%,620px); } .mzaCard-head { inset:16px auto auto 16px; } }
  @media (max-width: 768px) {
    :root { --mzaC-slideW: min(95%,560px); }
    .mzaCard-head, .mzaCard-meta { max-width: 66%; }
    .mzaCard-title { font-size: clamp(18px, 4.6vw, 26px); }
    .mzaCard-head { inset: 14px auto auto 14px; }
    .mzaCard-meta { inset: auto 14px 16px 14px; }
    .mzaBtn { padding: 10px 14px; font-size: 13px; }
    .mzaCarousel-prev, .mzaCarousel-next { width: 38px; height: 38px; }
  }
  @media (max-width: 560px) {
    :root { --mzaC-slideW: min(97%,520px); --mzaPagH: 52px; }
    .mza-hint { display:none; }
    .mzaCard-head, .mzaCard-meta { max-width: 74%; }
    .mzaBtn { padding: 9px 12px; font-size: 12px; }
    .mzaCarousel-pagination { bottom: max(50px, calc(env(safe-area-inset-bottom) + 40px)); }
  }
  @media (max-height: 560px) {
    :root { --mzaCardH: clamp(220px, 66vh, 420px); }
    .mzaCard-kicker { display:none; }
    .mzaCard-head { top: 10px; }
    .mzaCard-meta { bottom: 10px; }
  }
  @media (max-height: 400px) { .mzaCard-head { display:none; } }
  @media (prefers-reduced-motion: reduce) {
    .mzaCard::before, .mzaPar-1, .mzaPar-2 { transition: none; }
  }

  .cards-wrap {
    max-width: 1180px; margin: 0 auto;
    min-height: calc(100vh - 118px);
    display: flex; flex-direction: column; justify-content: center;
    padding: clamp(14px, 2.6vh, 26px) clamp(10px, 3vw, 30px) 16px;
  }

  .cards { display: flex; height: clamp(320px, calc(100vh - 250px), 560px); }
  .card {
    position: relative; flex: 1 1 0%; min-width: 64px;
    margin: 7px; border-radius: 26px; overflow: hidden;
    cursor: pointer; background: #12151c;
    transition: flex-grow .55s cubic-bezier(.05,.61,.41,.95),
                margin .55s cubic-bezier(.05,.61,.41,.95),
                border-radius .55s cubic-bezier(.05,.61,.41,.95);
    will-change: flex-grow;
    box-shadow: inset 0 0 0 1px rgba(255,255,255,.07);
  }
  .card.active {
    flex-grow: 900; margin: 0; border-radius: 34px; cursor: default;
    box-shadow: 0 26px 60px rgba(0,0,0,.6), inset 0 0 0 1px rgba(255,255,255,.12);
  }
  .card .cimg {
    position: absolute; inset: 0; width: 100%; height: 100%;
    object-fit: cover; object-position: center;
    filter: brightness(.5) saturate(.85);
    transform: scale(1.03);
    transition: filter .5s, transform .7s cubic-bezier(.05,.61,.41,.95);
  }
  @media (hover: hover) { .card:not(.active):hover .cimg { filter: brightness(.72) saturate(1); } }
  .card.active .cimg { filter: blur(38px) brightness(.46) saturate(1.25); transform: scale(1.22); }

  /* 完整图：竖图/长图展开时整张显示，两侧由底层虚化图补满 */
  .card .cfull {
    position: absolute; inset: 0; width: 100%; height: 100%;
    object-fit: contain; object-position: center;
    opacity: 0; transform: scale(.985);
    transition: opacity .5s, transform .6s cubic-bezier(.05,.61,.41,.95);
    filter: drop-shadow(0 12px 34px rgba(0,0,0,.55));
    pointer-events: none;
  }
  .card.active .cfull { opacity: 1; transform: scale(1); }
  /* 横图比例接近卡片框，直接用 cover 铺满，只裁掉很少上下边 */
  .card .cfull.wide { object-fit: cover; }

  .card .shadow {
    position: absolute; left: 0; right: 0; bottom: 0; height: 58%;
    background: linear-gradient(0deg, rgba(4,6,10,.92), rgba(4,6,10,.45) 45%, transparent);
    opacity: 0; transition: opacity .5s; pointer-events: none;
  }
  .card.active .shadow { opacity: 1; }

  .card .label {
    position: absolute; left: 16px; right: 16px; bottom: 16px;
    display: flex; align-items: center; gap: 11px; pointer-events: none;
  }
  .card .icon {
    flex: none; width: 38px; height: 38px; border-radius: 50%;
    display: grid; place-items: center; font-size: 16px;
    background: #fff; color: #14171e;
    box-shadow: 0 6px 18px rgba(0,0,0,.45);
    transition: background .45s, color .45s, box-shadow .45s;
  }
  .card:not(.active) .icon {
    background: rgba(255,255,255,.12); color: #fff;
    backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px);
    box-shadow: inset 0 0 0 1px rgba(255,255,255,.2);
    filter: grayscale(1) brightness(1.6);
  }
  .card .info { display: flex; flex-direction: column; gap: 2px; min-width: 0; color: #fff; }
  .card .info > div {
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    text-shadow: 0 2px 14px rgba(0,0,0,.85);
    transition: opacity .45s, transform .5s cubic-bezier(.05,.61,.41,.95);
  }
  .card .info .main { font-size: 15px; font-weight: 700; letter-spacing: .2px; }
  .card .info .sub { font-size: 12px; opacity: .8; transition-delay: .06s; }
  .card:not(.active) .info > div { opacity: 0; transform: translateX(16px); }

  .card .acts {
    position: absolute; right: 14px; bottom: 14px; display: flex; gap: 8px;
    opacity: 0; transform: translateY(12px); pointer-events: none; transition: .38s;
  }
  .card.active .acts { opacity: 1; transform: none; pointer-events: auto; transition-delay: .12s; }
  .card .acts .pill { padding: 7px 13px; font-size: 12.5px; backdrop-filter: blur(6px); background: rgba(10,12,16,.55); }
  .card .acts .pill:hover { background: rgba(255,255,255,.2); }
  .card .acts .pill.primary {
    background: var(--txt); color: var(--bg); font-weight: 700; border-color: var(--txt);
  }
  .card .acts .pill.primary:hover { background: transparent; color: var(--txt); }

  .cards-bar {
    display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
    padding: 15px 2px 0; font-size: 12.5px; color: var(--muted);
  }
  .cards-bar .num { color: var(--txt); font-weight: 600; font-variant-numeric: tabular-nums; }
  .cards-bar .tip { flex: 1 1 180px; }
  .cards-bar .pill { padding: 6px 13px; font-size: 12.5px; }

  @media (max-width: 700px) {
    .cards { height: min(52vh, 420px); }
    .card { margin: 5px; min-width: 46px; border-radius: 20px; }
    .card.active { border-radius: 24px; }
    .card .label { left: 12px; right: 12px; bottom: 12px; gap: 8px; }
    .card .icon { width: 32px; height: 32px; font-size: 14px; }
    .card .info .main { font-size: 13px; }
    .card .acts { right: 10px; bottom: 58px; }
    .card .acts .pill { padding: 6px 10px; font-size: 11.5px; }
    .cards-bar { padding-top: 12px; gap: 10px; }
    .cards-bar .tip { display: none; }
    .cards-bar .num { flex: 1 1 auto; }
  }

  @media (max-width: 560px) {
    .count { display: none; }
    .modes .mlbl { display: none; }
    .modes button { padding: 7px 12px; }
  }

  @media (max-width: 820px) { .count .load-n { display: none; } }

  @media (max-width: 620px) {
    .brand small { display: none; }
    .back span { display: none; }
    .filters { top: 57px; }
    .count { font-size: 12px; }
    .navbtn { display: none; }
    .flip-hud { gap: 8px; }
    .hud-acts .pill span.lbl { display: none; }
  }
  @media (prefers-reduced-motion: reduce) {
    * { animation-duration: .01ms !important; transition-duration: .01ms !important; }
  }

  /* ============================================================
     From Uiverse.io by Nawsome - https://uiverse.io/Nawsome/ugly-skunk-66
     MIT License, Copyright (c) Nawsome
     首屏加载遮罩：三层方块逐级收束成省略号
     原 .container / .loader 已作用域化为 .wpload / .wpload-cube，避免与页面既有类名冲突
     ============================================================ */
  .wpload {
    position: fixed; inset: 0; z-index: 200;
    display: grid; place-items: center;
    background: radial-gradient(120% 90% at 50% 45%, #0e1119 0%, var(--bg) 64%);
    transition: opacity .5s ease, visibility .5s;
  }
  .wpload.off { opacity: 0; visibility: hidden; pointer-events: none; }

  /* 固定 160×100 的坐标系，动画的 top/left 50% + 负 margin 才能与原作完全一致 */
  .wpload-box { position: relative; width: 160px; height: 100px; }

  .wpload-cube {
    position: absolute; top: 50%; left: 50%; z-index: 10;
    width: 160px; height: 100px; margin-left: -80px; margin-top: -50px;
    border-radius: 5px; background: #1e3f57;
    animation: wpDot1 3s cubic-bezier(.55, .3, .24, .99) infinite;
  }
  .wpload-cube:nth-child(2) {
    z-index: 11; width: 150px; height: 90px;
    margin-top: -45px; margin-left: -75px;
    border-radius: 3px; background: #3c517d;
    animation-name: wpDot2;
  }
  .wpload-cube:nth-child(3) {
    z-index: 12; width: 40px; height: 20px;
    margin-top: 50px; margin-left: -20px;
    border-radius: 0 0 5px 5px; background: #6bb2cd;
    animation-name: wpDot3;
  }
  @keyframes wpDot1 {
    3%, 97%  { width: 160px; height: 100px; margin-top: -50px; margin-left: -80px; }
    30%, 36% { width: 80px;  height: 120px; margin-top: -60px; margin-left: -40px; }
    63%, 69% { width: 40px;  height: 80px;  margin-top: -40px; margin-left: -20px; }
  }
  @keyframes wpDot2 {
    3%, 97%  { height: 90px; width: 150px; margin-left: -75px; margin-top: -45px; }
    30%, 36% { width: 70px;  height: 96px; margin-left: -35px; margin-top: -48px; }
    63%, 69% { width: 32px;  height: 60px; margin-left: -16px; margin-top: -30px; }
  }
  @keyframes wpDot3 {
    3%, 97%  { height: 20px; width: 40px; margin-left: -20px; margin-top: 50px; }
    30%, 36% { width: 8px;  height: 8px; margin-left: -5px;  margin-top: 49px; border-radius: 8px; }
    63%, 69% { width: 16px; height: 4px; margin-left: -8px;  margin-top: -37px; border-radius: 10px; }
  }

  /* 读屏文字；仅「减少动态」时改为可见的状态说明（此时方块动画被全局规则冻结，静态色块没有意义） */
  .wpload-txt {
    position: absolute; width: 1px; height: 1px; overflow: hidden;
    clip-path: inset(50%); white-space: nowrap;
    font-size: 13px; color: var(--muted); letter-spacing: .04em;
  }
  @media (prefers-reduced-motion: reduce) {
    .wpload-box { display: none; }
    .wpload-txt {
      position: static; width: auto; height: auto; overflow: visible; clip-path: none;
    }
  }

  /* ================= 回到顶部浮标 =================
     From Uiverse.io by waliddu001 - https://uiverse.io/waliddu001/orange-panther-33
     MIT License, Copyright (c) vinodjangid07 (Vinod Jangid), waliddu001
     与首页同一套样式：50px 圆 + 4px 紫光晕，hover 展开成 140px 胶囊、箭头飞出、文字自下升起。
     配色改成本页深色主题变量（--acc / --bg），文案中文。 */
  .ubtn {
    --ubtn-bg: var(--acc);
    --ubtn-hover: var(--acc-2);
    --ubtn-ring: rgba(122, 162, 255, .28);
    --ubtn-fg: #08090c;
    --ubtn-label: "回到顶部";

    position: fixed;
    right: clamp(16px, 3vw, 34px);
    bottom: calc(clamp(16px, 3vw, 34px) + env(safe-area-inset-bottom, 0px));
    z-index: 35;
    width: 50px; height: 50px;
    display: flex; align-items: center; justify-content: center;
    border: none; border-radius: 50%;
    background-color: var(--ubtn-bg);
    box-shadow: 0 0 0 4px var(--ubtn-ring);
    font-weight: 600; font-family: inherit;
    text-decoration: none; cursor: pointer; overflow: hidden;
    transition: width .3s, border-radius .3s, background-color .3s, opacity .35s, transform .35s;
  }
  .ubtn svg { width: 12px; transition: transform .3s; }
  .ubtn path { fill: var(--ubtn-fg); }
  .ubtn:hover { width: 140px; border-radius: 50px; background-color: var(--ubtn-hover); }
  .ubtn:hover svg { transform: translateY(-200%); }
  .ubtn::before {
    position: absolute; bottom: -20px;
    content: var(--ubtn-label);
    color: var(--ubtn-fg); font-size: 0; white-space: nowrap;
  }
  .ubtn:hover::before { font-size: 13px; opacity: 1; bottom: unset; transition-duration: .3s; }
  .ubtn:focus-visible { outline: 2px solid var(--acc); outline-offset: 5px; }
  /* 未滚过一屏时收起，避免压住首屏；翻页模式锁滚动时也隐藏 */
  .ubtn.off { opacity: 0; pointer-events: none; transform: translateY(14px); }
  @media (prefers-reduced-motion: reduce) {
    .ubtn, .ubtn svg { transition: none; }
  }

  /* ============ Liquid Glass 胶囊导航（三页统一，自包含变量） ============ */
  :root {
    --lg-glass-bg: rgba(255,255,255,.34);
    --lg-glass-border: rgba(255,255,255,.7);
    --lg-glass-shadow: rgba(70,50,100,.10);
    --lg-highlight: rgba(255,255,255,.92);
    --lg-caustic: rgba(255,255,255,.3);
    --lg-reflect-start: rgba(255,255,255,.5);
    --lg-reflect-end: rgba(255,255,255,0);
    --lg-glare: rgba(255,255,255,.4);
    --lg-pill-bg: rgba(253,249,240,.96);
    --lg-pill-shadow: 0 4px 12px rgba(0,0,0,.05), 0 1px 2px rgba(0,0,0,.03), inset 0 0 0 1px rgba(255,255,255,.7);
    --lg-ink: rgba(43,34,51,.55);
    --lg-ink-active: rgba(43,34,51,.96);
    --lg-blob-1: #cfe0f5; --lg-blob-2: #e4d6f0; --lg-blob-3: #f6e3c8;
    --lg-blob-op: .28;
  }
  /* 深色：同时兼容主页 :root[data-theme] / 壁纸墙 html[data-theme] / API body.dark */
  :root[data-theme="dark"], html[data-theme="dark"], body.dark {
    --lg-glass-bg: rgba(38,34,50,.5);
    --lg-glass-border: rgba(255,255,255,.16);
    --lg-glass-shadow: rgba(0,0,0,.8);
    --lg-highlight: rgba(255,255,255,.22);
    --lg-caustic: rgba(255,255,255,.06);
    --lg-reflect-start: rgba(255,255,255,.16);
    --lg-glare: rgba(255,255,255,.14);
    --lg-pill-bg: rgba(92,84,116,.8);
    --lg-pill-shadow: 0 4px 12px rgba(0,0,0,.5), 0 1px 2px rgba(0,0,0,.3), inset 0 1px 1px rgba(255,255,255,.18);
    --lg-ink: rgba(236,229,218,.58);
    --lg-ink-active: #fff;
    --lg-blob-op: .38;
  }
  .lg-nav {
    position: relative; display: flex; align-items: center; flex: none;
    padding: 4px; border-radius: 99px;
    background: var(--lg-glass-bg);
    backdrop-filter: blur(22px) saturate(150%);
    -webkit-backdrop-filter: blur(22px) saturate(150%);
    box-shadow:
      0 18px 40px -14px var(--lg-glass-shadow),
      0 6px 16px -8px var(--lg-glass-shadow),
      inset 0 1px 2px -1px var(--lg-highlight),
      inset 0 -1px 2px -1px var(--lg-caustic),
      inset 0 0 0 1px var(--lg-glass-border);
    transition: box-shadow .5s ease, background .5s ease;
    z-index: 1;
  }
  .lg-blobs { position:absolute; inset:0; border-radius:99px; overflow:hidden; z-index:0; pointer-events:none; }
  .lg-blob { position:absolute; width:80px; height:80px; border-radius:50%; filter:blur(26px); opacity:var(--lg-blob-op);
    animation: lgfloat 18s infinite alternate ease-in-out; }
  .lg-blob.a { background:var(--lg-blob-1); top:-40px; left:-10px; }
  .lg-blob.b { background:var(--lg-blob-2); bottom:-50px; left:38%; animation-delay:-6s; }
  .lg-blob.c { background:var(--lg-blob-3); top:-40px; right:-10px; animation-delay:-12s; }
  @keyframes lgfloat { 0%{transform:translate(0,0) scale(1)} 50%{transform:translate(12px,8px) scale(1.15)} 100%{transform:translate(-8px,6px) scale(.95)} }
  .lg-nav::before {
    content:''; position:absolute; top:1px; left:1px; right:1px; height:46%;
    border-radius:99px 99px 22px 22px / 99px 99px 11px 11px;
    background:linear-gradient(180deg,var(--lg-reflect-start),var(--lg-reflect-end));
    pointer-events:none; z-index:5;
  }
  .lg-glare-box { position:absolute; inset:0; border-radius:99px; overflow:hidden; pointer-events:none; z-index:4; }
  .lg-glare { position:absolute; inset:0; opacity:0; transition:opacity .3s ease;
    background:radial-gradient(circle 70px at var(--x,50%) var(--y,50%), var(--lg-glare) 0%, transparent 100%);
    mix-blend-mode:overlay; }
  .lg-nav:hover .lg-glare { opacity:1; }
  .lg-items { position:relative; display:flex; align-items:center; gap:2px; z-index:3; }
  .lg-pill { position:absolute; top:0; left:0; height:100%; border-radius:99px;
    background:var(--lg-pill-bg); box-shadow:var(--lg-pill-shadow);
    transition:transform .5s cubic-bezier(.34,1.3,.64,1), width .5s cubic-bezier(.34,1.3,.64,1), background .5s ease, box-shadow .5s ease;
    z-index:1; pointer-events:none; }
  .lg-btn { position:relative; display:flex; align-items:center; z-index:2;
    height:40px; padding:0 17px; border:0; border-radius:99px; background:transparent;
    font:inherit; font-size:.84rem; font-weight:500; color:var(--lg-ink);
    text-decoration:none; white-space:nowrap; cursor:pointer; -webkit-tap-highlight-color:transparent;
    transition:color .25s ease; }
  .lg-btn .lg-content { display:flex; align-items:center; gap:7px; pointer-events:none;
    transition:transform .2s cubic-bezier(.32,.72,0,1); }
  .lg-btn .lg-content svg { width:17px; height:17px; }
  .lg-btn:active .lg-content { transform:scale(.9); }
  .lg-btn.on { color:var(--lg-ink-active); }
  .lg-btn:hover { text-decoration:none; color:var(--lg-ink-active); }
  .lg-nav svg { display:block; }
  @media (prefers-reduced-motion: reduce) {
    .lg-blob { animation:none; }
    .lg-pill { transition:transform .01s, width .01s; }
  }
  @media (max-width: 560px) {
    .lg-nav { padding:3px; }
    .lg-btn { height:32px; padding:0 10px; font-size:.76rem; }
    .lg-items { gap:2px; overflow-x:auto; scrollbar-width:none; -webkit-overflow-scrolling:touch; max-width:56vw; }
    .lg-items::-webkit-scrollbar { display: none; }
  }
</style>
</head>
<body>

<!-- 首屏加载遮罩 — From Uiverse.io by Nawsome - https://uiverse.io/Nawsome/ugly-skunk-66 -->
<div class="wpload" id="wpload" role="status" aria-live="polite">
  <div class="wpload-box" aria-hidden="true">
    <div class="wpload-cube"></div>
    <div class="wpload-cube"></div>
    <div class="wpload-cube"></div>
  </div>
  <span class="wpload-txt">正在打开图库…</span>
</div>

<!-- 遮罩：移动端展开侧边栏时盖住内容 -->
<div class="sb-scrim" id="sbScrim"></div>

<!-- 左侧可折叠侧边栏 -->
<aside class="sb" id="gnav" aria-label="主导航">
  <div class="sb-head">
    <span class="sb-logo" aria-hidden="true">W</span>
    <span class="sb-brand">Wallpaper</span>
    <button class="sb-toggle" id="sbToggle" title="收起侧边栏" aria-label="切换侧边栏">
      <svg viewBox="0 0 24 24"><path d="M15 18l-6-6 6-6"/></svg>
    </button>
  </div>
  <div class="sb-body" id="gnavScroll">
    <!-- 浏览模式 -->
    <nav class="sb-group" id="modes" role="tablist" aria-label="浏览模式">
      <span class="sb-cap"><span class="cap-lbl">浏览</span></span>
      <button class="sb-item" role="tab" data-mode="wall" aria-selected="true" data-label="壁纸墙">
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
        <span class="lbl">壁纸墙</span>
      </button>
      <button class="sb-item" role="tab" data-mode="flip" aria-selected="false" data-label="翻页">
        <svg viewBox="0 0 24 24"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
        <span class="lbl">翻页</span>
      </button>
      <button class="sb-item" role="tab" data-mode="cards" aria-selected="false" data-label="手风琴">
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18M15 3v18"/></svg>
        <span class="lbl">手风琴</span>
      </button>
      <button class="sb-item" role="tab" data-mode="carousel" aria-selected="false" data-label="视差轮播">
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
        <span class="lbl">视差轮播</span>
      </button>
    </nav>

    <!-- 分类图库 -->
    <nav class="sb-group" id="albumChips" aria-label="分类图库">
      <button class="sb-cap collapsible" id="catCap" aria-expanded="true" aria-controls="catList">
        <span class="cap-lbl">分类图库</span><span class="cap-chev">▾</span>
      </button>
      <div class="sb-search" id="catSearchBox">
        <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4-4"/></svg>
        <input type="search" id="catSearch" placeholder="搜索分类…" autocomplete="off" aria-label="搜索分类">
      </div>
      <div class="sb-catlist" id="catList">
        <button class="sb-item" data-album="" aria-selected="true" data-label="全部图库">
          <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/></svg>
          <span class="lbl">全部图库</span>
        </button>
      </div>
    </nav>

    <!-- 其他入口 -->
    <nav class="sb-group" aria-label="其他">
      <span class="sb-cap"><span class="cap-lbl">其他</span></span>
      <button class="sb-item" id="navApiHome" data-label="API 首页">
        <svg viewBox="0 0 24 24"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22v-8h6v8"/></svg>
        <span class="lbl">API 首页</span>
      </button>
      <button class="sb-item" id="navToTop" data-label="回到顶部">
        <svg viewBox="0 0 24 24"><path d="M12 19V5M5 12l7-7 7 7"/></svg>
        <span class="lbl">回到顶部</span>
      </button>
    </nav>
  </div>
</aside>
<div class="sb-tip" id="sbTip" aria-hidden="true"></div>

<!-- ============ 第一层：全局导航（API 风格顶栏） ============ -->
<header class="topbar">
  <button class="menu-btn" id="menuBtn" aria-label="开关侧栏">
    <svg viewBox="0 0 24 24"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
  </button>

  <form class="nav-search" id="navSearchForm" autocomplete="off" role="search">
    <div class="nav-search-input">
      <input type="search" id="navSearch" placeholder="搜索当前壁纸…" aria-label="搜索壁纸">
      <button type="submit" title="搜索" aria-label="搜索">
        <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4-4"/></svg>
      </button>
    </div>
  </form>

  <div class="spacer"></div>

  <!-- 三页统一玻璃胶囊导航：置于右上角 -->
  <div class="lg-nav" id="lgNav">
    <div class="lg-blobs"><i class="lg-blob a"></i><i class="lg-blob b"></i><i class="lg-blob c"></i></div>
    <div class="lg-glare-box"><div class="lg-glare" id="lgGlare"></div></div>
    <div class="lg-items" id="lgItems">
      <div class="lg-pill" id="lgPill"></div>
      <a class="lg-btn" href="./">
        <span class="lg-content"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9.5 12 3l9 6.5"/><path d="M5 9.5V21h14V9.5"/><path d="M9.5 21v-6h5v6"/></svg><span>主页</span></span>
      </a>
      <a class="lg-btn active" href="wall.php">
        <span class="lg-content"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg><span>壁纸墙</span></span>
      </a>
      <a class="lg-btn" href="api.html">
        <span class="lg-content"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg><span>API 示例</span></span>
      </a>
    </div>
  </div>

  <label class="tt" title="深色 / 浅色">
    <input class="tt-input" type="checkbox" id="themeToggle" role="switch" aria-label="深色模式">
    <svg class="tt-svg" viewBox="0 0 69.667 44" xmlns="http://www.w3.org/2000/svg">
      <g transform="translate(3.5 3.5)">
        <g transform="matrix(1, 0, 0, 1, -3.5, -3.5)">
          <rect class="tt-container" fill="#d9d2c4" transform="translate(3.5 3.5)" rx="17.5" height="35" width="60.667"></rect>
        </g>
        <g class="tt-button" transform="translate(2.333 2.333)">
          <g class="tt-sun">
            <g transform="matrix(1, 0, 0, 1, -5.83, -5.83)">
              <circle fill="#f0e3b8" transform="translate(5.83 5.83)" r="15.167" cy="15.167" cx="15.167"></circle>
            </g>
            <g transform="matrix(1, 0, 0, 1, -5.83, -5.83)">
              <path fill="rgba(246,254,247,0.29)" transform="translate(9.33 9.33)" d="M11.667,0A11.667,11.667,0,1,1,0,11.667,11.667,11.667,0,0,1,11.667,0Z"></path>
            </g>
            <circle fill="#fbf1cf" transform="translate(8.167 8.167)" r="7" cy="7" cx="7"></circle>
          </g>
          <g class="tt-moon">
            <g transform="matrix(1, 0, 0, 1, -31.5, -5.83)">
              <circle fill="#cce6ee" transform="translate(31.5 5.83)" r="15.167" cy="15.167" cx="15.167"></circle>
            </g>
            <g class="tt-patches" fill="#a6cad0" transform="translate(-24.415 -1.009)">
              <circle transform="translate(43.009 4.496)" r="2" cy="2" cx="2"></circle>
              <circle transform="translate(39.366 17.952)" r="2" cy="2" cx="2"></circle>
              <circle transform="translate(33.016 8.044)" r="1" cy="1" cx="1"></circle>
              <circle transform="translate(51.081 18.888)" r="1" cy="1" cx="1"></circle>
              <circle transform="translate(33.016 22.503)" r="1" cy="1" cx="1"></circle>
              <circle transform="translate(50.081 10.53)" r="1.5" cy="1.5" cx="1.5"></circle>
            </g>
          </g>
        </g>
        <g transform="matrix(1, 0, 0, 1, -3.5, -3.5)">
          <path class="tt-cloud" fill="#fff" transform="translate(-3466.47 -160.94)" d="M3512.81,173.815a4.463,4.463,0,0,1,2.243.62.95.95,0,0,1,.72-1.281,4.852,4.852,0,0,1,2.623.519c.034.02-.5-1.968.281-2.716a2.117,2.117,0,0,1,2.829-.274,1.821,1.821,0,0,1,.854,1.858c.063.037,2.594-.049,3.285,1.273s-.865,2.544-.807,2.626a12.192,12.192,0,0,1,2.278.892c.553.448,1.106,1.992-1.62,2.927a7.742,7.742,0,0,1-3.762-.3c-1.28-.49-1.181-2.65-1.137-2.624s-1.417,2.2-2.623,2.2a4.172,4.172,0,0,1-2.394-1.206,3.825,3.825,0,0,1-2.771.774c-3.429-.46-2.333-3.267-2.2-3.55A3.721,3.721,0,0,1,3512.81,173.815Z"></path>
        </g>
        <g class="tt-stars" fill="#def8ff" transform="translate(3.585 1.325)">
          <path transform="matrix(-1, 0.017, -0.017, -1, 24.231, 3.055)" d="M.774,0,.566.559,0,.539.458.933.25,1.492l.485-.361.458.394L1.024.953,1.509.592.943.572Z"></path>
          <path transform="matrix(-0.777, 0.629, -0.629, -0.777, 23.185, 12.358)" d="M1.341.529.836.472.736,0,.505.46,0,.4.4.729l-.231.46L.605.932l.4.326L.9.786Z"></path>
          <path transform="matrix(0.438, 0.899, -0.899, 0.438, 23.177, 29.735)" d="M.015,1.065.475.9l.285.365L.766.772l.46-.164L.745.494.751,0,.481.407,0,.293.285.658Z"></path>
          <path transform="translate(12.677 0.388) rotate(104)" d="M1.161,1.6,1.059,1,1.574.722.962.607.86,0,.613.572,0,.457.446.881.2,1.454l.516-.274Z"></path>
          <path transform="matrix(-0.07, 0.998, -0.998, -0.07, 11.066, 15.457)" d="M.873,1.648l.114-.62L1.579.945,1.03.62,1.144,0,.706.464.157.139.438.7,0,1.167l.592-.083Z"></path>
          <path transform="translate(8.326 28.061) rotate(11)" d="M.593,0,.638.724,0,.982l.7.211.045.724.36-.64.7.211L1.342.935,1.7.294,1.063.552Z"></path>
          <path transform="translate(5.012 5.962) rotate(172)" d="M.816,0,.5.455,0,.311.323.767l-.312.455.516-.215.323.456L.827.911,1.343.7.839.552Z"></path>
          <path transform="translate(2.218 14.616) rotate(169)" d="M1.261,0,.774.571.114.3.487.967,0,1.538.728,1.32l.372.662.047-.749.728-.218L1.215.749Z"></path>
        </g>
      </g>
    </svg>
  </label>
</header>

<!-- ============ 第二层：页面工具栏 ============ -->
<div class="toolbar">
  <div class="tb-title">
    <h1>壁纸图库</h1>
    <span class="tb-crumb">全库浏览</span>
  </div>
  <label class="tb-search" title="搜索当前已加载壁纸">
    <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4-4"/></svg>
    <input type="search" id="wallSearch" placeholder="搜索壁纸…" autocomplete="off" aria-label="搜索壁纸">
  </label>

  <div class="tb-tools">
    <span class="count" id="countTxt">正在加载…</span>
    <button class="icon-btn" id="shuffleBtn" title="换一批顺序">🔀</button>
    <div class="tb-group" id="sortSeg" role="group" aria-label="排序">
      <button data-sort="random" class="on" title="随机排序">随机</button>
      <button data-sort="new" title="最近添加">最新</button>
      <button data-sort="name" title="按名称">名称</button>
    </div>
    <div class="tb-group" id="viewSeg" role="group" aria-label="展示模式">
      <button data-mode="wall" class="on" title="网格">
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
      </button>
      <button data-mode="flip" title="翻页">
        <svg viewBox="0 0 24 24"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
      </button>
      <button data-mode="cards" title="手风琴">
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18M15 3v18"/></svg>
      </button>
      <button data-mode="carousel" title="视差轮播">
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
      </button>
    </div>
  </div>
</div>

<!-- ============ 第三层：筛选操作区 ============ -->
<div class="filters">
  <span class="filter-label">筛选</span>
  <div class="seg" id="orientSeg">
    <button data-o="" class="on">全部</button>
    <button data-o="landscape">横屏</button>
    <button data-o="portrait">竖屏</button>
  </div>
</div>

<!-- 壁纸墙 -->
<main id="wallView">
  <div class="grid" id="grid"></div>
  <div class="feed-end" id="feedEnd" style="display:none"></div>
</main>

<!-- 翻页 -->
<section id="flipView" aria-label="翻页浏览">
  <div class="stage" id="stage">
    <div class="glow" id="glow"></div>
    <div class="page under" id="pageUnder"><img alt=""></div>
    <div class="page top" id="pageTop">
      <img alt="当前壁纸">
      <div class="shade" id="shade"></div>
    </div>
  </div>
  <div class="flip-hint" id="flipHint">拖动图片或按 ← → 翻页</div>
  <button class="navbtn prev" id="btnPrev" title="上一张">‹</button>
  <button class="navbtn next" id="btnNext" title="下一张">›</button>

  <div class="flip-hud">
    <div class="flip-meta">
      <b id="flipTitle">—</b>
      <span id="flipSub"></span>
    </div>
    <div class="hud-acts">
      <button class="pill" id="btnAuto">▶ <span class="lbl">自动播放</span></button>
      <button class="pill" id="btnSetFlip">🖥 <span class="lbl">设为壁纸</span></button>
      <button class="pill primary" id="btnDlFlip">⬇ <span class="lbl">下载原图</span></button>
    </div>
  </div>
  <div class="progress"><i id="progBar"></i></div>
</section>

<!-- 手风琴 -->
<section id="cardsView" aria-label="手风琴浏览">
  <div class="cards-wrap">
    <div class="cards" id="cards"></div>
    <div class="cards-bar">
      <span class="num" id="cardsNum">正在加载…</span>
      <span class="tip">点击竖条展开 · 双击看全屏 · ← → 切换</span>
      <button class="pill" id="cardsShuffle">🔀 换一批</button>
    </div>
  </div>
</section>

<!-- 视差轮播 -->
<section id="carouselView" aria-label="视差轮播浏览" aria-roledescription="carousel">
  <div class="mzaBackdrop" id="mzaBackdrop" aria-hidden="true"></div>
  <div class="mzaCarousel" id="mzaCarousel">
    <div class="mzaCarousel-viewport" tabindex="0">
      <div class="mzaCarousel-track" id="mzaTrack"></div>
    </div>
    <div class="mzaCarousel-controls">
      <button class="mzaCarousel-prev" id="mzaPrev" aria-label="上一张" type="button">‹</button>
      <button class="mzaCarousel-next" id="mzaNext" aria-label="下一张" type="button">›</button>
    </div>
    <div class="mzaCarousel-pagination" id="mzaDots" role="tablist" aria-label="选择壁纸"></div>
    <div class="mzaCarousel-progress" aria-hidden="true"><span class="mzaCarousel-progressBar" id="mzaProg"></span></div>
  </div>
  <div class="mza-hud">
    <span class="mza-hint">拖拽 / ← → 切换 · 悬停暂停</span>
    <button class="pill" id="mzaSet">🖥 <span class="lbl">设为壁纸</span></button>
    <button class="pill primary" id="mzaDl">⬇ <span class="lbl">下载原图</span></button>
  </div>
</section>

<!-- 灯箱 -->
<div class="lightbox" id="lightbox">
  <button class="lb-close" id="lbClose" title="关闭（Esc）">✕</button>
  <div class="lb-stage"><img id="lbImg" alt=""></div>
  <button class="lb-nav prev" id="lbPrev" title="上一张（←）">‹</button>
  <button class="lb-nav next" id="lbNext" title="下一张（→）">›</button>
  <div class="lb-bar">
    <div class="lb-info" id="lbInfo"></div>
    <div class="hud-acts">
      <button class="pill" id="lbSet">🖥 设为壁纸</button>
      <button class="pill primary" id="lbDl">⬇ 下载原图</button>
    </div>
  </div>
</div>

<div class="toast" id="toast"></div>

<script>
'use strict';

// ============================================================
// 基础配置与状态
// ============================================================
const API = 'random.php';
const AGENT_KEY = 'wallpaperAgentBase';
const DEFAULT_AGENT = 'http://127.0.0.1:5899';
const PER_PAGE = 48;
const REDUCE_MOTION = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const S = {
  mode: 'wall',          // wall | flip | cards | carousel
  album: '',             // 相册 ID（空 = 全部）
  orientation: '',       // '' | landscape | portrait
  sort: 'random',        // random | new | name（后端支持）
  seed: 0,
  page: 0,
  pages: 1,
  total: 0,
  items: [],
  keys: new Set(),
  loading: false,
  agentOnline: false,
  albumNames: {},
  generations: 0,        // 防止筛选切换时旧请求回填
};

const $ = (id) => document.getElementById(id);
const grid = $('grid');
const feedEnd = $('feedEnd');

// 加载动效：8 根柱子依次呼吸（Uiverse dull-vampirebat-56，见上方 CSS 注释）
const FEED_SPIN = '<span class="wpldr" aria-hidden="true">' + '<i></i>'.repeat(8) + '</span>';

// 已取回但尚未渲染的下一页（预加载结果），{ gen, page, data }
let pre = null;       // { gen, page, data } 已取回、待渲染
let preTask = null;   // { gen, page, p }   正在飞的预取，避免同一页请求两次

// ============================================================
// 小工具
// ============================================================
function toast(msg, cls) {
  const t = $('toast');
  t.textContent = msg;
  t.className = 'toast on' + (cls ? ' ' + cls : '');
  clearTimeout(toast._t);
  toast._t = setTimeout(() => { t.className = 'toast'; }, 2600);
}

function fmtSize(w, h) {
  if (!w || !h) return '';
  return w + '×' + h;
}

/** 分辨率 → 通俗档位（4K / 2K / 1080p） */
function resLabel(w, h) {
  const long = Math.max(w, h);
  if (long >= 3800) return '4K+';
  if (long >= 2500) return '2K';
  if (long >= 1900) return '1080p';
  return '';
}

/**
 * 大图预览地址：原图按「自身比例」缩到 max 边（等于不裁剪、只缩放），
 * 由 image.php 服务端缩放并缓存 24h —— 比原图小一个数量级，翻页才跟手。
 * 下载按钮仍然用原图，保证画质。
 */
function previewUrl(it, max) {
  if (!it) return '';
  max = max || 1920;
  if (!it.w || !it.h) return it.md;
  // 超大图（≈8K 以上）服务端缩放容易吃光内存，直接用现成的 md 变体
  if (it.w * it.h > 36e6) return it.md;
  return it.full + '&ar=' + encodeURIComponent(it.w + 'x' + it.h) + '&max=' + max;
}

/**
 * 给 img 设置预览图。
 *  - 先挂上已缓存的 md 小图（立刻有画面，绝不白屏）
 *  - 同时后台加载服务端缩放好的大图，就绪后无缝替换
 *  - 加载失败（超大图 / 网络）时退回 md
 */
function setImg(el, it, max) {
  if (!el || !it) return;
  el.dataset.md = it.md || '';
  el.dataset.fellback = '';
  const full = previewUrl(it, max);
  if (full === it.md) { el.src = it.md; return; }

  el.src = it.md;
  const token = (el._tk = (el._tk || 0) + 1);
  const pre = new Image();
  pre.onload = () => {
    if (el._tk !== token) return;
    el.src = full;
    focusReveal(el);
  };
  pre.src = full;
}

/**
 * 「拉取原图」的过渡：从虚化的预览合焦到清晰大图，像相机对焦。
 * 只动 filter —— 灯箱的 pop（opacity/transform）、手风琴展开的 scale、
 * 翻页的 3D transform 各自独立，互不覆盖；动画结束自动回到各自 CSS 值。
 * 背景虚化层（.cimg）本就该糊，跳过。
 */
function focusReveal(el) {
  if (!el || !el.animate || REDUCE_MOTION) return;
  if (el.classList.contains('cimg')) return;
  // 连续翻页时先撤掉上一次的对焦，否则会读到它的中间值、叠出残留模糊
  el.getAnimations().forEach(a => { if (a.id === 'focusReveal') a.cancel(); });
  const base = getComputedStyle(el).filter;
  const b = (!base || base === 'none') ? '' : base + ' ';
  const anim = el.animate(
    [{ filter: b + 'blur(8px)' }, { filter: base || 'none' }],
    { duration: 420, easing: 'cubic-bezier(.2,.7,.3,1)' }
  );
  anim.id = 'focusReveal';
}

// 任何预览图失败（500 / 网络抖动）→ 退回小图，页面不会留白；只降级一次，避免死循环
document.addEventListener('error', (e) => {
  const el = e.target;
  if (!el || el.tagName !== 'IMG') return;
  if (el.dataset.fellback === '1' || !el.dataset.md) return;
  el.dataset.fellback = '1';
  el.src = el.dataset.md;
}, true);

function agentBase() {
  return (localStorage.getItem(AGENT_KEY) || DEFAULT_AGENT).replace(/\/+$/, '');
}

/** 相册名：优先用接口带的，其次查相册表 */
function albumOf(it) {
  return it.album_name || S.albumNames[it.album_id] || '';
}

// ============================================================
// 数据加载
// ============================================================
async function loadAlbums() {
  try {
    const r = await fetch(`${API}?mode=chevereto&action=albums`, { cache: 'no-store' });
    const d = await r.json();
    const albums = (d.albums || []).filter(a => a.count > 0).sort((a, b) => b.count - a.count);
    albums.forEach(a => { S.albumNames[a.id] = a.name; });

    const box = $('catList');
    box.querySelectorAll('.sb-item[data-album]:not([data-album=""])').forEach(el => el.remove());
    const folderSvg = '<svg viewBox="0 0 24 24"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>';
    albums.forEach(a => {
      const b = document.createElement('button');
      b.className = 'sb-item';
      b.dataset.album = a.id;
      b.dataset.label = a.name;
      b.dataset.count = a.count;
      b.title = a.name + '（' + a.count + '）';
      b.setAttribute('aria-selected', String(String(a.id) === String(S.album)));
      b.innerHTML = folderSvg + '<span class="lbl">' + escapeHtml(a.name) + '</span><span class="n">' + a.count + '</span>';
      box.appendChild(b);
    });
    // 分类异步加载后，确保选中态与搜索过滤一致
    syncNav(false);
    if ($('catSearch').value.trim()) filterCats($('catSearch').value);
  } catch (e) {
    // 相册拉不到不影响浏览全库
  }
}

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/**
 * 首屏加载遮罩（Uiverse: Nawsome / ugly-skunk-66）
 * 退出条件是「第一批图片已有画面」而不是「请求返回」，
 * 否则骨架被清掉、图片还没解码，会闪一下空框。
 */
const wpLoadEl = document.getElementById('wpload');
let wpLoadGone = false;

function hideBootLoader() {
  if (wpLoadGone || !wpLoadEl) return;
  wpLoadGone = true;
  wpLoadEl.classList.add('off');
  setTimeout(() => wpLoadEl.remove(), 600);   // 与 CSS 的 .5s 淡出对齐，留 100ms 余量
}

/** 等首屏前 8 张图出图（或 2.6s 超时）再放人进来 */
function armBootExit() {
  if (wpLoadGone) return;
  const imgs = [...grid.querySelectorAll('.tile img')].slice(0, 8);
  if (!imgs.length) return hideBootLoader();   // 空相册 / 报错页，直接放行

  let left = imgs.length, fired = false;
  const go = () => { if (!fired) { fired = true; hideBootLoader(); } };
  imgs.forEach(im => {
    if (im.complete) { if (--left === 0) go(); return; }
    im.addEventListener('load', () => { if (--left === 0) go(); }, { once: true });
    im.addEventListener('error', () => { if (--left === 0) go(); }, { once: true });
  });
  setTimeout(go, 2600);
}

/** 兜底：8 秒内无论成败都放人进来，遮罩绝不把人锁在门外 */
setTimeout(hideBootLoader, 8000);

/** 重置并加载第一页 */
async function reload(keepScroll) {
  S.generations++;
  const gen = S.generations;
  S.page = 0;
  S.pages = 1;
  S.total = 0;
  S.items = [];
  S.keys.clear();
  pre = null;
  preTask = null;
  CARDS.base = 0;
  CARDS.i = 0;
  grid.innerHTML = '';
  showSkeletons(18);
  feedEnd.style.display = 'flex';
  feedEnd.innerHTML = FEED_SPIN + '正在加载…';
  if (!keepScroll) window.scrollTo({ top: 0, behavior: 'auto' });

  await loadMore(gen);
  if (S.mode === 'cards' && gen === S.generations) renderCards();
  if (S.mode === 'carousel' && gen === S.generations) Mza.rebuild();
}

// ============================================================
// 预加载：滚到底之前先把下一页的数据和头几张图拉回来
// ============================================================
/** 统一的列表请求串，预取和正式加载必须完全一致才能复用缓存 */
function listQuery(page) {
  const q = new URLSearchParams({
    mode: 'chevereto',
    action: 'list',
    format: 'json',
    page: String(page),
    per_page: String(PER_PAGE),
    sort: S.sort,
    seed: String(S.seed),
  });
  if (S.album) q.set('album', S.album);
  if (S.orientation) q.set('orientation', S.orientation);
  return q;
}

/** 预热浏览器缓存：下一页头几张提前下载并解码，滚到时直接出图而不是先白框 */
function warmupTiles(items) {
  (items || []).slice(0, 6).forEach(it => {
    if (!it.md) return;
    const im = new Image();
    im.decoding = 'async';
    im.src = it.md;
  });
}

/** 取下一页备用。gen 对不上就丢弃，避免切换相册后旧结果回填 */
function prefetchNext() {
  if (S.loading || S.page >= S.pages) return;
  const page = S.page + 1;
  const gen = S.generations;
  if (pre && pre.gen === gen && pre.page === page) return;
  if (preTask && preTask.gen === gen && preTask.page === page) return;

  const task = (async () => {
    const r = await fetch(`${API}?${listQuery(page)}`);
    if (gen !== S.generations) return null;
    const d = await r.json();
    if (d.error) return null;
    pre = { gen, page, data: d };
    warmupTiles(d.items);
    return d;
  })().catch(() => null).finally(() => {
    // 只有自己还是当前任务时才清，避免把后来者顶掉
    if (preTask && preTask.task === task) preTask = null;
  });

  preTask = { gen, page, task };
}

async function loadMore(gen) {
  if (S.loading || S.page >= S.pages) return;
  if (gen !== undefined && gen !== S.generations) return;

  S.loading = true;
  const nextPage = S.page + 1;
  let ok = false;
  try {
    let d = null;
    // 命中已取回的页：零等待；命中正在飞的预取：等它，绝不重复请求同一页
    if (pre && pre.gen === S.generations && pre.page === nextPage) {
      d = pre.data;
      pre = null;
    } else if (preTask && preTask.gen === S.generations && preTask.page === nextPage) {
      d = await preTask.task;
      pre = null;
    }
    if (!d) {
      const r = await fetch(`${API}?${listQuery(nextPage)}`, { cache: 'no-store' });
      d = await r.json();
    }
    if (gen !== undefined && gen !== S.generations) return; // 已切换筛选，丢弃
    if (d.error) throw new Error(d.message || '接口返回错误');

    S.page = d.page;
    S.pages = d.pages;
    S.total = d.total;

    const fresh = (d.items || []).filter(it => !S.keys.has(it.key));
    fresh.forEach(it => S.keys.add(it.key));
    S.items = S.items.concat(fresh);

    renderTiles(fresh);
    updateCount();
    endFeed();

    // 翻页模式若正显示，刷新当前页显示（首次进入时当前图可能还是旧的）
    if (S.mode === 'flip') flipRefresh();
    ok = true;
  } catch (e) {
    if (gen !== undefined && gen !== S.generations) return;
    feedEnd.innerHTML = `加载失败：${escapeHtml(e.message)} —— 稍后重试或换个相册`;
    if (!S.items.length) {
      grid.innerHTML = `<div class="empty"><h3>没有拿到图片</h3><div>${escapeHtml(e.message)}</div></div>`;
    }
  } finally {
    S.loading = false;
    armBootExit();          // 首屏已出图就撤遮罩；后续加载更多时这里已 no-op
  }

  // 一页落地就接着备下一页，用户滚到时数据已在手上
  if (ok) {
    prefetchNext();
    // 补检查必须等瀑布流的 measure 跑完（它在 rAF 里设置 grid-row-end），
    // 否则此刻格子还没撑开高度，feedEnd 会被误判成"已贴底"而连锁拉满整页
    setTimeout(() => armNearCheck(FILL_PX), 350);
  }
}

function updateCount() {
  const parts = [];
  if (S.album) parts.push(S.albumNames[S.album] || '相册');
  parts.push(`共 ${S.total.toLocaleString()} 张`);
  const head = parts.join(' · ');
  $('countTxt').innerHTML = escapeHtml(head) + `<span class="load-n"> · 已加载 ${S.items.length}</span>`;
}

function endFeed() {
  if (S.page >= S.pages) {
    feedEnd.style.display = 'flex';
    feedEnd.innerHTML = `— 已经到底了，共 ${S.items.length} 张 —`;
  } else {
    feedEnd.style.display = 'flex';
    feedEnd.innerHTML = FEED_SPIN + '继续下拉加载更多…';
  }
}

// ============================================================
// 壁纸墙：格子渲染 + 瀑布流布局
// ============================================================
const ROW_H = 4, GAP = 14;

function showSkeletons(n) {
  feedEnd.style.display = 'none';
  const frag = document.createDocumentFragment();
  for (let i = 0; i < n; i++) {
    const d = document.createElement('div');
    d.className = 'tile skel';
    const ar = [0.66, 0.75, 1, 1.33, 1.5, 1.78, 2][i % 7];
    d.dataset.ar = ar;
    frag.appendChild(d);
  }
  grid.appendChild(frag);
  requestAnimationFrame(() => {
    grid.querySelectorAll('.tile.skel').forEach(measure);
  });
}

function renderTiles(items) {
  // 首次渲染移除骨架
  grid.querySelectorAll('.skel').forEach(el => el.remove());

  const frag = document.createDocumentFragment();
  items.forEach((it, idx) => {
    const ar = (it.w && it.h) ? (it.w / it.h) : 1.6;
    const fig = document.createElement('figure');
    fig.className = 'tile';
    fig.dataset.ar = ar;
    fig.dataset.key = it.key;
    fig.dataset.name = (it.name || '').toLowerCase();
    fig.dataset.album = (albumOf(it) || '').toLowerCase();
    fig.style.aspectRatio = ar;   // 先占位，避免图片加载后跳动

    const img = document.createElement('img');
    // 这里必须用 md：chevereto 的 .th. 变体是 320×320 方形裁切，会切掉两侧
    // 构图；md 保持原比例（如 500×281）。首页光场底纹用 th 无妨，那是纯色块。
    img.src = it.md;
    img.alt = it.name || '壁纸';
    img.loading = 'lazy';
    img.decoding = 'async';
    // 首屏前几张提高优先级，其余降到底，把带宽让给可视区
    img.fetchPriority = idx < 4 ? 'high' : 'low';
    img.addEventListener('load', () => { img.classList.add('loaded'); measure(fig); });
    img.addEventListener('error', () => { fig.style.display = 'none'; });

    const cap = document.createElement('figcaption');
    const res = resLabel(it.w, it.h);
    cap.innerHTML = `<b>${fmtSize(it.w, it.h) || ''}</b><span>${escapeHtml(res ? res + ' · ' + albumOf(it) : albumOf(it))}</span>`;

    const quick = document.createElement('div');
    quick.className = 'quick';
    quick.innerHTML = `<button data-act="set" title="设为桌面壁纸">🖥</button>
                       <button data-act="dl" title="下载原图">⬇</button>`;
    quick.addEventListener('click', (e) => {
      e.stopPropagation();
      const act = e.target.closest('button')?.dataset.act;
      if (act === 'dl') downloadItem(it);
      if (act === 'set') setWallpaper(it);
    });

    fig.append(img, cap, quick);
    fig.addEventListener('click', () => openLightbox(it));
    frag.appendChild(fig);
  });
  // 必须在 appendChild 之前取快照：DocumentFragment 的子节点会被全部转移进 grid，
  // 之后再读 frag.children 得到的是空数组，新格子就永远不跑 measure()，
  // 高度塌成 grid-auto-rows 的 4px，整页高度失真（表现为滚不到底、无限拉页）
  const added = Array.from(frag.children);
  grid.appendChild(frag);
  requestAnimationFrame(() => added.forEach(measure));
}

/** 按真实宽高比计算网格行跨度（瀑布流核心） */
function measure(el) {
  const ar = parseFloat(el.dataset.ar) || 1.6;
  const w = el.clientWidth || 240;
  const h = w / ar;
  el.style.gridRowEnd = `span ${Math.max(1, Math.ceil((h + GAP) / (ROW_H + GAP)))}`;
}

let resizeTimer;
window.addEventListener('resize', () => {
  clearTimeout(resizeTimer);
  resizeTimer = setTimeout(() => {
    grid.querySelectorAll('.tile:not(.skel)').forEach(measure);
    if (S.mode === 'flip') { syncStageBox(); layoutStage(); }
    if (S.mode === 'cards') renderCards();
    moveSlider();
  }, 160);
});

// ============================================================
// 无限滚动（含预加载）
// ============================================================
// 不用 IntersectionObserver：它只在「相交状态发生变化」时回调，
// 一旦加载提示长时间停在触发区内（内容没撑开、或某次加载前就已在区内），
// 状态不再变化，就再也不会触发，表现为「滚到底不动了」。
// 改成按滚动位置判断 + rAF 去重，逻辑单一且可复现。
const PRELOAD_PX = 1400;       // 滚动时：距底部还有约 1.7 屏就开始取下一页
const FILL_PX = 180;           // 加载完成后的补检查：只有真正贴底才继续，避免连锁拉满
let nearTick = 0;

function nearEnd(limit) {
  if (S.loading || S.page >= S.pages || S.mode !== 'wall') return false;
  return feedEnd.getBoundingClientRect().top < window.innerHeight + limit;
}

function armNearCheck(limit) {
  if (nearTick) return;
  const lim = (limit === undefined) ? PRELOAD_PX : limit;
  nearTick = requestAnimationFrame(() => {
    nearTick = 0;
    if (nearEnd(lim)) loadMore(S.generations);
  });
}

window.addEventListener('scroll', () => armNearCheck(), { passive: true });

// ============================================================
// 下载 & 设为壁纸
// ============================================================
async function downloadItem(it) {
  const name = it.name || ('wallpaper-' + Date.now() + '.jpg');
  try {
    const r = await fetch(it.full, { cache: 'force-cache' });
    if (!r.ok) throw new Error('HTTP ' + r.status);
    const b = await r.blob();
    const url = URL.createObjectURL(b);
    const a = document.createElement('a');
    a.href = url; a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 3000);
    toast('已开始下载 · ' + name, 'ok');
  } catch (e) {
    window.open(it.full, '_blank');
    toast('浏览器不支持直接下载，已在新标签打开');
  }
}

async function checkAgent() {
  const ctl = new AbortController();
  const timer = setTimeout(() => ctl.abort(), 2500);
  try {
    const r = await fetch(agentBase() + '/health', { cache: 'no-store', signal: ctl.signal });
    clearTimeout(timer);
    const d = await r.json();
    S.agentOnline = !!(d.ok && d.supported);
  } catch (_) {
    clearTimeout(timer);
    S.agentOnline = false;
  }
  // 关键：公网 http 页面里 fetch 本机 127.0.0.1 会被浏览器 Local Network Access
  // 直接掐掉，探活必然失败。但「设为壁纸」已改走 wallpaper:// 协议（属于导航，
  // 不受 LNA 限制），所以按钮绝不能因探活失败就禁用——否则永远点不了。
  // 探活结果只作为提示文案，不再锁按钮。
  document.querySelectorAll('#btnSetFlip, #lbSet').forEach(b => {
    b.disabled = false;
    b.title = S.agentOnline
      ? '设为桌面壁纸（本机代理在线）'
      : '设为桌面壁纸 · 点击唤起本机代理（浏览器若提示请点「允许」）';
  });
}

/**
 * 用隐藏 <a> 触发 wallpaper:// 协议。
 * 协议唤起属于「导航」而非 fetch，绕开浏览器对「公网页面 → 127.0.0.1」的
 * Local Network Access 拦截；exe 端自带兜底（服务没起也会自己下载+设置）。
 * 用 a.click() 而非 iframe：Chrome 对链接点击的协议导航最可靠，且不会跳走当前页。
 */
function launchViaScheme(action, target) {
  const q = target ? 'url=' + encodeURIComponent(target) : '_=' + Date.now();
  const scheme = 'wallpaper://' + action + '?' + q;
  try {
    const a = document.createElement('a');
    a.href = scheme;
    a.style.display = 'none';
    document.body.appendChild(a);
    a.click();
    setTimeout(() => a.remove(), 1000);
    return true;
  } catch (_) {
    return false;
  }
}

async function setWallpaper(it) {
  if (!it) return;
  // 按本机屏幕比例裁一刀，铺满不黑边
  const ar = `${window.screen.width}x${window.screen.height}`;
  const url = it.full + '&ar=' + encodeURIComponent(ar) + '&max=3840';
  const ok = launchViaScheme('set', url);
  if (ok) {
    toast('已请求本机代理 · 浏览器若提示请点「允许」，稍后看桌面', 'ok');
  } else {
    toast('无法唤起本机代理 —— 请确认已安装', 'err');
  }
}

// ============================================================
// 灯箱
// ============================================================
let lbIndex = -1;

function openLightbox(it) {
  lbIndex = S.items.findIndex(x => x.key === it.key);
  if (lbIndex < 0) lbIndex = 0;
  renderLightbox();
  $('lightbox').classList.add('on');
  document.body.style.overflow = 'hidden';
}

function renderLightbox() {
  const it = S.items[lbIndex];
  if (!it) return;
  const img = $('lbImg');
  setImg(img, it, 2000);
  img.alt = it.name || '';
  const res = resLabel(it.w, it.h);
  $('lbInfo').innerHTML = `<b>${lbIndex + 1} / ${S.items.length}</b> · ${fmtSize(it.w, it.h)}`
    + (res ? ` · ${res}` : '') + (albumOf(it) ? ` · ${escapeHtml(albumOf(it))}` : '');
}

function closeLightbox() {
  $('lightbox').classList.remove('on');
  document.body.style.overflow = S.mode === 'flip' ? 'hidden' : '';
}

function lbStep(dir) {
  const ni = lbIndex + dir;
  if (ni < 0 || ni >= S.items.length) {
    // 到边界：若还有更多页，边加载边等待
    if (dir > 0 && S.page < S.pages) {
      loadMore(S.generations).then(() => {
        if (S.items[lbIndex + 1]) { lbIndex++; renderLightbox(); }
      });
    }
    return;
  }
  lbIndex = ni;
  renderLightbox();
}

$('lbClose').addEventListener('click', closeLightbox);
$('lbPrev').addEventListener('click', (e) => { e.stopPropagation(); lbStep(-1); });
$('lbNext').addEventListener('click', (e) => { e.stopPropagation(); lbStep(1); });
$('lightbox').addEventListener('click', (e) => {
  if (e.target === $('lightbox') || e.target.classList.contains('lb-stage')) closeLightbox();
});
$('lbDl').addEventListener('click', () => downloadItem(S.items[lbIndex]));
$('lbSet').addEventListener('click', () => setWallpaper(S.items[lbIndex]));

// ============================================================
// 翻页模式
// ============================================================
const FLIP = {
  i: 0,
  animating: false,
  drag: null,       // {x0, y0, dir, active}
  auto: null,
  touched: false,
};

const pageTop = $('pageTop'), pageUnder = $('pageUnder'), shade = $('shade');
const stage = $('stage');

function curItem() { return S.items[FLIP.i]; }

/** 依据图片比例 + 舞台实际可用尺寸，算出「正好装下」的像素尺寸 */
function fitPage(w, h) {
  const padX = 28, padY = 11;
  const maxW = Math.max(160, stage.clientWidth - padX * 2);
  const maxH = Math.max(120, stage.clientHeight - padY * 2);
  const ar = (w && h) ? w / h : 16 / 9;
  let pw = maxW, ph = pw / ar;
  if (ph > maxH) { ph = maxH; pw = ph * ar; }
  return { w: Math.round(pw), h: Math.round(ph) };
}

/** 让舞台让开顶栏、筛选条与底部 HUD */
function syncStageBox() {
  const filters = document.querySelector('.filters');
  const top = filters ? filters.getBoundingClientRect().bottom : 96;
  stage.style.top = Math.round(top + 6) + 'px';
}

function layoutStage() {
  const it = curItem();
  if (!it) return;
  const { w, h } = fitPage(it.w, it.h);
  [pageTop, pageUnder].forEach(p => { p.style.width = w + 'px'; p.style.height = h + 'px'; });
}

/** 切到翻页时确保有内容 */
function flipRefresh() {
  if (!S.items.length) { $('flipTitle').textContent = '正在加载…'; return; }
  FLIP.i = Math.min(FLIP.i, S.items.length - 1);
  const it = S.items[FLIP.i];
  layoutStage();
  setImg(pageTop.querySelector('img'), it);
  // 背景虚化同图：竖屏手机看横屏壁纸时，空白区域不至于一片死黑
  $('glow').style.backgroundImage = `url("${it.md}")`;  // 虚化用已缓存的 md 图即可
  shade.style.opacity = 0;
  pageTop.style.transform = '';
  pageTop.style.opacity = 1;
  pageUnder.style.transform = 'scale(1.02)';
  pageUnder.style.opacity = 1;

  const sub = [];
  if (it.w && it.h) sub.push(fmtSize(it.w, it.h));
  const res = resLabel(it.w, it.h);
  if (res) sub.push(res);
  if (albumOf(it)) sub.push(albumOf(it));
  $('flipTitle').textContent = `第 ${FLIP.i + 1} 张`;
  $('flipSub').textContent = sub.join(' · ');
  $('progBar').style.width = S.total ? ((FLIP.i + 1) / S.total * 100).toFixed(2) + '%' : '0%';
  preloadAround();
}

function preloadAround() {
  for (let k = 1; k <= 2; k++) {
    const it = S.items[FLIP.i + k];
    if (it) { const im = new Image(); im.src = previewUrl(it); }
  }
}

/**
 * 翻一页。
 * 视觉模型：当前这张像纸页一样，绕「左（或右）边缘」在 3D 中翻出去，
 * 底下那张同时从轻微放大状态回正 —— 就是拿在手里的样册被翻过一页。
 */
async function flipTo(dir) {
  if (FLIP.animating || !S.items.length) return;

  let target = FLIP.i + dir;
  if (target < 0) return;

  if (target >= S.items.length) {
    if (S.page < S.pages) {
      await loadMore(S.generations);
    }
    if (target >= S.items.length) { toast('已经是最后一张了'); return; }
  }

  const next = S.items[target];
  if (!next) return;

  FLIP.animating = true;
  const topImg = pageTop.querySelector('img');
  const underImg = pageUnder.querySelector('img');

  // 尺寸不同则先同步舞台尺寸（同时给个过渡，避免突兀跳动）
  const size = fitPage(next.w, next.h);
  setImg(underImg, next);
  pageUnder.style.width = size.w + 'px';
  pageUnder.style.height = size.h + 'px';

  const origin = dir > 0 ? 'left center' : 'right center';
  pageTop.style.transformOrigin = origin;
  pageUnder.style.transformOrigin = 'center center';

  const deg = dir > 0 ? -118 : 118;

  const a1 = pageTop.animate([
    { transform: 'rotateY(0deg)', opacity: 1, filter: 'brightness(1)' },
    { transform: `rotateY(${deg * 0.55}deg)`, opacity: .98, filter: 'brightness(.82)', offset: .55 },
    { transform: `rotateY(${deg}deg)`, opacity: 0, filter: 'brightness(.62)' },
  ], { duration: 720, easing: 'cubic-bezier(.32,.06,.28,1)', fill: 'forwards' });

  const a2 = pageUnder.animate([
    { transform: 'scale(1.07)', opacity: .55, filter: 'brightness(.7) blur(4px)' },
    { transform: 'scale(1)', opacity: 1, filter: 'brightness(1) blur(0px)' },
  ], { duration: 720, easing: 'cubic-bezier(.32,.06,.28,1)', fill: 'forwards' });

  shade.animate([{ opacity: 0 }, { opacity: .85 }], { duration: 720, fill: 'forwards' });

  try { await Promise.all([a1.finished, a2.finished]); } catch (_) {}

  // 提交这一页
  FLIP.i = target;
  a1.cancel(); a2.cancel();
  shade.getAnimations().forEach(a => a.cancel());
  pageTop.style.transform = '';
  pageTop.style.opacity = 1;
  pageTop.style.width = size.w + 'px';
  pageTop.style.height = size.h + 'px';
  setImg(pageTop.querySelector('img'), next);
  shade.style.opacity = 0;
  pageUnder.style.width = size.w + 'px';
  pageUnder.style.height = size.h + 'px';
  setImg(pageUnder.querySelector('img'), S.items[target + 1] || next);
  pageUnder.style.transform = 'scale(1.02)';

  flipRefresh();
  FLIP.animating = false;

  // 接近已加载尾部 → 后台续一页，翻起来不断档
  if (FLIP.i > S.items.length - 6 && S.page < S.pages) loadMore(S.generations);
}

// ---- 拖拽翻页 ----
stage.addEventListener('pointerdown', (e) => {
  if (FLIP.animating || e.button !== 0) return;
  if (e.target.closest('button')) return;
  FLIP.drag = { x0: e.clientX, y0: e.clientY, dir: 0, moved: false };
  stage.classList.add('grabbing');
  stage.setPointerCapture?.(e.pointerId);
});

stage.addEventListener('pointermove', (e) => {
  const d = FLIP.drag;
  if (!d || FLIP.animating) return;
  const dx = e.clientX - d.x0;
  const dy = e.clientY - d.y0;
  if (!d.moved && Math.abs(dx) < 8 && Math.abs(dy) < 8) return;
  if (Math.abs(dy) > Math.abs(dx) && !d.moved) return; // 竖向滑动交给页面滚动

  if (!d.dir) {
    d.dir = dx < 0 ? 1 : -1;       // 左拖 = 下一张
    pageTop.style.transformOrigin = d.dir > 0 ? 'left center' : 'right center';
    // 预铺底图
    const ni = FLIP.i + d.dir;
    if (S.items[ni]) {
      setImg(pageUnder.querySelector('img'), S.items[ni]);
      const sz = fitPage(S.items[ni].w, S.items[ni].h);
      pageUnder.style.width = sz.w + 'px';
      pageUnder.style.height = sz.h + 'px';
    }
  }
  d.moved = true;

  const p = Math.min(1, Math.abs(dx) / (window.innerWidth * 0.55));
  const deg = (d.dir > 0 ? -1 : 1) * 105 * p;
  pageTop.style.transform = `rotateY(${deg}deg)`;
  shade.style.opacity = (p * .85).toFixed(3);
  pageUnder.style.transform = `scale(${(1.06 - .06 * p).toFixed(3)})`;
  pageUnder.style.opacity = (0.55 + 0.45 * p).toFixed(3);
});

stage.addEventListener('pointerup', (e) => {
  const d = FLIP.drag;
  stage.classList.remove('grabbing');
  if (!d) return;
  FLIP.drag = null;
  if (!d.moved) return;

  const dx = e.clientX - d.x0;
  const p = Math.min(1, Math.abs(dx) / (window.innerWidth * 0.55));

  if (p > 0.3) {
    // 顺势完成这一页：从当前角度继续转到终点
    const dir = d.dir;
    pageTop.style.transform = '';
    shade.style.opacity = 0;
    pageUnder.style.transform = 'scale(1.02)';
    // 回退到起点再走正式动画，保证节奏一致
    FLIP.i = dir > 0 ? FLIP.i : FLIP.i; // no-op，仅表意
    flipCommitWith(dir, p);
  } else {
    // 没拖够 → 弹回
    pageTop.animate([
      { transform: pageTop.style.transform },
      { transform: 'rotateY(0deg)' },
    ], { duration: 260, easing: 'ease-out' });
    pageTop.style.transform = '';
    shade.animate([{ opacity: shade.style.opacity }, { opacity: 0 }], { duration: 260 });
    shade.style.opacity = 0;
    pageUnder.animate([
      { transform: pageUnder.style.transform || 'scale(1.02)' },
      { transform: 'scale(1.02)' },
    ], { duration: 260, easing: 'ease-out' });
    pageUnder.style.transform = 'scale(1.02)';
    pageUnder.style.opacity = 1;
  }
});

/** 拖动释放后，按已有进度把这一页翻完 */
function flipCommitWith(dir, progress) {
  if (FLIP.animating) return;
  const target = FLIP.i + dir;
  if (dir < 0 && target < 0) { flipRefresh(); return; }
  if (dir > 0 && target >= S.items.length) { flipRefresh(); return; }

  FLIP.animating = true;
  const next = S.items[target];
  const startDeg = (dir > 0 ? -1 : 1) * 105 * progress;
  const endDeg = dir > 0 ? -118 : 118;
  pageTop.style.transformOrigin = dir > 0 ? 'left center' : 'right center';

  const a1 = pageTop.animate([
    { transform: `rotateY(${startDeg}deg)`, opacity: 1, filter: 'brightness(.9)' },
    { transform: `rotateY(${endDeg}deg)`, opacity: 0, filter: 'brightness(.62)' },
  ], { duration: 420, easing: 'cubic-bezier(.3,.05,.3,1)', fill: 'forwards' });

  a1.finished.then(() => {
    a1.cancel();
    FLIP.i = target;
    const size = fitPage(next.w, next.h);
    pageTop.style.width = size.w + 'px';
    pageTop.style.height = size.h + 'px';
    setImg(pageTop.querySelector('img'), next);
    pageTop.style.transform = '';
    pageTop.style.opacity = 1;
    shade.style.opacity = 0;
    pageUnder.style.width = size.w + 'px';
    pageUnder.style.height = size.h + 'px';
    setImg(pageUnder.querySelector('img'), S.items[target + 1] || next);
    pageUnder.style.transform = 'scale(1.02)';
    pageUnder.style.opacity = 1;
    flipRefresh();
    FLIP.animating = false;
  }).catch(() => { FLIP.animating = false; });
}

// ---- 滚轮翻页（节流 + 累积，避免触控板一口气翻十几页）----
let wheelAcc = 0, wheelLock = 0;
window.addEventListener('wheel', (e) => {
  if (S.mode !== 'flip') return;
  const now = Date.now();
  if (now < wheelLock) return;
  wheelAcc += e.deltaY + e.deltaX;
  if (Math.abs(wheelAcc) > 90) {
    const dir = wheelAcc > 0 ? 1 : -1;
    wheelAcc = 0;
    wheelLock = now + 520;
    flipTo(dir);
  }
}, { passive: true });

// ---- 键盘 ----
window.addEventListener('keydown', (e) => {
  const lbOpen = $('lightbox').classList.contains('on');
  if (lbOpen) {
    if (e.key === 'Escape') { closeLightbox(); e.preventDefault(); }
    if (e.key === 'ArrowLeft') { lbStep(-1); e.preventDefault(); }
    if (e.key === 'ArrowRight') { lbStep(1); e.preventDefault(); }
    return;
  }
  if (S.mode === 'flip') {
    if (e.key === 'ArrowLeft') { stopAuto(); flipTo(-1); }
    if (e.key === 'ArrowRight' || e.key === ' ') { stopAuto(); flipTo(1); e.preventDefault(); }
    if (e.key === 'Escape') switchMode('wall');
  }
  if (S.mode === 'cards') {
    if (e.key === 'ArrowLeft') { cardsMove(-1); e.preventDefault(); }
    if (e.key === 'ArrowRight' || e.key === ' ') { cardsMove(1); e.preventDefault(); }
    if (e.key === 'Enter') {
      const it = S.items[CARDS.base + CARDS.i];
      if (it) openLightbox(it);
    }
    if (e.key === 'Escape') switchMode('wall');
  }
  if (S.mode === 'carousel' && e.key === 'Escape') switchMode('wall');
});

// ---- 自动播放 ----
function startAuto() {
  stopAuto();
  FLIP.auto = setInterval(() => flipTo(1), 4200);
  $('btnAuto').classList.add('primary');
  $('btnAuto').innerHTML = '⏸ <span class="lbl">暂停</span>';
}
function stopAuto() {
  if (FLIP.auto) { clearInterval(FLIP.auto); FLIP.auto = null; }
  $('btnAuto').classList.remove('primary');
  $('btnAuto').innerHTML = '▶ <span class="lbl">自动播放</span>';
}

$('btnPrev').addEventListener('click', () => { stopAuto(); flipTo(-1); });
$('btnNext').addEventListener('click', () => { stopAuto(); flipTo(1); });
$('btnAuto').addEventListener('click', () => { FLIP.auto ? stopAuto() : startAuto(); });
$('btnDlFlip').addEventListener('click', () => downloadItem(curItem()));
$('btnSetFlip').addEventListener('click', () => setWallpaper(curItem()));

// ============================================================
// 手风琴模式（Expanding flex cards）
//   一屏 5 条（窄屏 3 条），点哪条哪条横向展开；
//   数据与壁纸墙共用 S.items，翻到边界自动接下一批。
// ============================================================
const CARDS = { base: 0, i: 0 };
let cardsToken = 0;

const cardsStep = () => (window.innerWidth < 700 ? 3 : window.innerWidth < 1024 ? 4 : 5);

function buildCard(it, k) {
  const el = document.createElement('article');
  el.className = 'card' + (k === CARDS.i ? ' active' : '');
  el.dataset.k = k;
  el.dataset.key = it.key;
  el.tabIndex = k === CARDS.i ? 0 : -1;
  el.title = it.name || '';

  const img = document.createElement('img');
  img.className = 'cimg';
  img.alt = it.name || '';
  img.loading = k === CARDS.i ? 'eager' : 'lazy';
  img.decoding = 'async';
  // 展开的那条要清晰，其余竖条用 md 小图就够
  if (k === CARDS.i) setImg(img, it, 1400); else img.src = it.md;
  el.appendChild(img);

  const full = document.createElement('img');
  full.className = 'cfull' + ((it.w && it.h && it.w >= it.h) ? ' wide' : '');
  full.alt = '';
  full.decoding = 'async';
  if (k === CARDS.i) setImg(full, it, 1400); else full.src = it.md;
  el.appendChild(full);

  const sh = document.createElement('div');
  sh.className = 'shadow';

  const res = resLabel(it.w, it.h);
  const label = document.createElement('div');
  label.className = 'label';
  label.innerHTML =
    `<div class="icon">${(it.w && it.h && it.h > it.w) ? '📱' : '🖼'}</div>` +
    `<div class="info"><div class="main">${fmtSize(it.w, it.h) || '壁纸'}</div>` +
    `<div class="sub">${escapeHtml([res, albumOf(it)].filter(Boolean).join(' · ') || '壁纸图库')}</div></div>`;

  const acts = document.createElement('div');
  acts.className = 'acts';
  acts.innerHTML =
    `<button class="pill" data-act="set" title="设为桌面壁纸">🖥 设为壁纸</button>` +
    `<button class="pill" data-act="dl" title="下载原图">⬇ 下载</button>` +
    `<button class="pill primary" data-act="full" title="全屏查看">⤢ 看大图</button>`;
  acts.addEventListener('click', (e) => {
    e.stopPropagation();
    const a = e.target.closest('button')?.dataset.act;
    if (a === 'set') setWallpaper(it);
    if (a === 'dl') downloadItem(it);
    if (a === 'full') openLightbox(it);
  });

  el.append(sh, label, acts);
  el.addEventListener('click', () => cardsFocus(k));
  el.addEventListener('dblclick', () => openLightbox(it));
  return el;
}

/** 只切换 class，不重建 DOM —— 展开动画才连贯 */
function cardsFocus(k) {
  if (k < 0 || k >= cardsStep()) return;
  CARDS.i = k;
  document.querySelectorAll('#cards .card').forEach((el, i) => {
    const on = i === k;
    if (el.classList.contains('active') === on) return;
    el.classList.toggle('active', on);
    el.tabIndex = on ? 0 : -1;
    // 展开时把该张升级成高清预览
    if (on) {
      const item = S.items[CARDS.base + i];
      el.querySelectorAll('img').forEach(im => setImg(im, item, 1400));
    }
  });
  cardsNum();
}

function cardsNum() {
  const it = S.items[CARDS.base + CARDS.i];
  $('cardsNum').textContent = it
    ? `第 ${(CARDS.base + CARDS.i + 1).toLocaleString()} 张 · 共 ${S.total.toLocaleString()} 张`
    : '正在加载…';
}

async function renderCards(reset) {
  const token = ++cardsToken;
  const step = cardsStep();
  if (reset) { CARDS.base = 0; CARDS.i = 0; }

  // 当前批数据不够就从服务端补（和瀑布流同一个 seed，顺序一致）
  let guard = 0;
  while (S.items.length < CARDS.base + step && S.page < S.pages && guard++ < 4) {
    const n = S.items.length;
    await loadMore(S.generations);
    if (S.items.length === n) break;
  }
  if (token !== cardsToken) return;

  if (CARDS.base >= S.items.length && S.items.length) CARDS.base = 0;
  const avail = Math.min(step, S.items.length - CARDS.base);
  CARDS.i = Math.max(0, Math.min(CARDS.i, avail - 1));

  const box = $('cards');
  box.innerHTML = '';
  S.items.slice(CARDS.base, CARDS.base + step).forEach((it, k) => box.appendChild(buildCard(it, k)));
  cardsNum();
}

function cardsMove(dir) {
  const step = cardsStep();
  const n = Math.min(step, S.items.length - CARDS.base);
  const k = CARDS.i + dir;
  if (k >= 0 && k < n) { cardsFocus(k); return; }   // 批内移动

  if (dir > 0) {
    if (CARDS.base + step >= S.items.length && S.page >= S.pages) return;
    CARDS.base += step;
    CARDS.i = 0;
  } else {
    if (CARDS.base === 0) return;
    CARDS.base = Math.max(0, CARDS.base - step);
    CARDS.i = step - 1;
  }
  renderCards();
}

$('cardsShuffle').addEventListener('click', async () => {
  const step = cardsStep();
  const atEnd = CARDS.base + step >= S.items.length;
  CARDS.base = (atEnd && S.page >= S.pages) ? 0 : CARDS.base + step;
  CARDS.i = 0;
  await renderCards();
  toast('换了一批');
});

// ============================================================
// 视差轮播（Parallax Carousel，作用域 Mza）
// 源码来自 CodePen TheMOZZARELLA/QwyQGaG；数据改喂本站 S.items，
// 卡片按钮接 setWallpaper / downloadItem。控制器暴露到 window.Mza。
// ============================================================
const Mza = (function () {
  const root = $('mzaCarousel');
  const viewport = root.querySelector('.mzaCarousel-viewport');
  const track = $('mzaTrack');
  const dotsBox = $('mzaDots');
  const prog = $('mzaProg');
  const backdrop = $('mzaBackdrop');
  const isFF = typeof InstallTrigger !== 'undefined';
  let paintedIndex = -1;
  /** 把当前壁纸虚化后铺到轮播背景，换张时交叉淡入（图片解码后再切，避免闪白） */
  function paintBackdrop(idx) {
    if (!backdrop || idx === paintedIndex || !st.items[idx]) return;
    paintedIndex = idx;
    const url = st.items[idx].md || st.items[idx].thumb;
    if (!url) return;
    const img = new Image();
    img.onload = () => { if (paintedIndex === idx) backdrop.style.backgroundImage = `url("${url}")`; };
    img.src = url;
    if (img.complete) img.onload();
    backdrop.classList.add('on');
  }

  const O = {
    gap: 28, peek: 0.15, rotateY: 34, zDepth: 150,
    scaleDrop: 0.09, blurMax: 2, activeLeftBias: 0.12,
    interval: 4800, transitionMs: 900
  };
  const bp = [
    { mq: '(max-width:1200px)', gap:24, peek:.12, rotateY:28, zDepth:120, scaleDrop:.08, activeLeftBias:.1 },
    { mq: '(max-width:1000px)', gap:18, peek:.09, rotateY:22, zDepth:90,  scaleDrop:.07, activeLeftBias:.09 },
    { mq: '(max-width:768px)',  gap:14, peek:.06, rotateY:16, zDepth:70,  scaleDrop:.06, activeLeftBias:.08 },
    { mq: '(max-width:560px)',  gap:12, peek:.05, rotateY:12, zDepth:60,  scaleDrop:.05, activeLeftBias:.07 }
  ];
  if (isFF) { O.rotateY = 10; O.zDepth = 0; O.blurMax = 0; }

  const st = {
    items: [], n: 0, index: 0, pos: 0, slideW: 0, running: false,
    dragging: false, pointerId: null, x0: 0, v: 0, t0: 0, animating: false,
    hovering: false, startTime: 0, pausedAt: 0, rafId: 0, dots: []
  };
  const mod = (i, n) => ((i % n) + n) % n;
  const ease = x => 1 - Math.pow(1 - x, 4);
  const nearest = (from, target) => {
    let d = target - Math.round(from);
    if (d > st.n / 2) d -= st.n;
    if (d < -st.n / 2) d += st.n;
    return Math.round(from) + d;
  };

  function measure() {
    // 顶栏+筛选条是 sticky/fixed，会盖住卡片；把它们的实际底部作为轮播区顶部占位
    const filters = document.querySelector('.filters');
    const top = filters ? Math.ceil(filters.getBoundingClientRect().bottom) : 0;
    if (top && root.style.getPropertyValue('--mza-top') !== top + 'px') {
      root.style.setProperty('--mza-top', top + 'px');
    }
    // 用真实 slide 的布局宽度（不含 transform），它已由 CSS 变量 min(%,px) 解析，
    // 自动跟随断点与左侧导航占位，避免 JS 写死 880 与 CSS 不一致。
    const first = track.children[0];
    const w = first ? first.offsetWidth : 0;
    st.slideW = Math.max(200, Math.min(w || 880, viewport.clientWidth || 880));
  }

  function build() {
    st.items = S.items.slice(0, 24);           // 轮播只取前一批，避免 3D 层叠太多卡片
    st.n = st.items.length;
    track.innerHTML = '';
    dotsBox.innerHTML = '';
    st.dots = [];
    if (!st.n) return;
    st.items.forEach((it, i) => {
      const slide = document.createElement('article');
      slide.className = 'mzaCarousel-slide';
      slide.setAttribute('role', 'group');
      slide.setAttribute('aria-roledescription', 'slide');
      slide.setAttribute('aria-label', `${i + 1} / ${st.n}`);
      const card = document.createElement('div');
      card.className = 'mzaCard';
      card.style.setProperty('--mzaCard-bg', `url("${it.md}")`);
      // 标题用可读的分类名，不用「壁纸 N」序号，也不展示 hash 文件名（影响观感）
      const baseName = albumOf(it) || '精选壁纸';
      const kicker = (it.w && it.h ? it.w + ' × ' + it.h : '') || '随机壁纸';
      card.innerHTML =
        '<header class="mzaCard-head mzaPar-1"><h2 class="mzaCard-title">' + escapeHtml(baseName) +
        '</h2><p class="mzaCard-kicker">' + escapeHtml(kicker) + '</p></header>' +
        '<div class="mzaCard-meta mzaPar-2"><span class="mza-spacer"></span>' +
        '<button class="mzaBtn" data-act="set">设为壁纸</button>' +
        '<button class="mzaBtn ghost" data-act="dl">下载</button></div>';
      card.querySelector('[data-act="set"]').addEventListener('click', () => setWallpaper(it));
      card.querySelector('[data-act="dl"]').addEventListener('click', () => downloadItem(it));
      slide.appendChild(card);
      track.appendChild(slide);

      const dot = document.createElement('button');
      dot.type = 'button';
      dot.className = 'mzaCarousel-dot';
      dot.setAttribute('role', 'tab');
      dot.setAttribute('aria-label', `第 ${i + 1} 张`);
      dot.addEventListener('click', () => goTo(i));
      dotsBox.appendChild(dot);
      st.dots.push(dot);
    });
    measure();
    st.index = 0; st.pos = 0;
    render(true);
  }

  function render(markActive) {
    if (!st.n) return;
    const span = st.slideW + O.gap;
    const tiltX = parseFloat(root.style.getPropertyValue('--mzaTiltX') || 0);
    const tiltY = parseFloat(root.style.getPropertyValue('--mzaTiltY') || 0);
    const slides = track.children;
    for (let i = 0; i < st.n; i++) {
      let d = i - st.pos;
      if (d > st.n / 2) d -= st.n;
      if (d < -st.n / 2) d += st.n;
      const weight = Math.max(0, 1 - Math.abs(d) * 2);
      const bias = -st.slideW * O.activeLeftBias * weight;
      const tx = d * span + bias;
      const depth = -Math.abs(d) * O.zDepth;
      const rot = -d * O.rotateY;
      const scale = 1 - Math.min(Math.abs(d) * O.scaleDrop, 0.42);
      const blur = Math.min(Math.abs(d) * O.blurMax, O.blurMax);
      const s = slides[i];
      if (isFF) {
        s.style.transform = `translate(${tx}px,-50%) scale(${scale})`;
        s.style.filter = 'none';
      } else {
        s.style.transform = `translate3d(${tx}px,-50%,${depth}px) rotateY(${rot}deg) scale(${scale})`;
        s.style.filter = `blur(${blur}px)`;
      }
      s.style.zIndex = Math.round(1000 - Math.abs(d) * 10);
      if (markActive) s.dataset.state = st.index === i ? 'active' : 'rest';
      const card = s.firstElementChild;
      const pb = Math.max(-1, Math.min(1, -d));
      card.style.setProperty('--mzaParX', (pb * 48 + tiltY * 2).toFixed(2) + 'px');
      card.style.setProperty('--mzaParY', (tiltX * -1.5).toFixed(2) + 'px');
      card.style.setProperty('--mzaParBgX', (pb * -64 + tiltY * -2.4).toFixed(2) + 'px');
      card.style.setProperty('--mzaParBgY', (tiltX * -0.52).toFixed(2) + 'px');
    }
    const active = mod(Math.round(st.pos), st.n);
    // 小屏只显示当前点附近的窗口，避免 24 个圆点挤爆一行
    const maxDots = viewport.clientWidth < 520 ? 9 : (viewport.clientWidth < 820 ? 15 : st.n);
    let lo = 0, showAll = maxDots >= st.n;
    if (!showAll) {
      lo = active - Math.floor(maxDots / 2);
      if (lo < 0) lo = 0;
      if (lo + maxDots > st.n) lo = st.n - maxDots;
    }
    st.dots.forEach((d, i) => {
      d.setAttribute('aria-selected', i === active ? 'true' : 'false');
      d.style.display = (showAll || (i >= lo && i < lo + maxDots)) ? '' : 'none';
    });
    if (markActive) paintBackdrop(active);
  }

  function afterSnap(i) {
    st.index = mod(Math.round(st.pos), st.n);
    st.pos = st.index;
    st.animating = false;
    render(true);
    st.startTime = performance.now();
    st.pausedAt = 0;
    prog.style.transform = 'scaleX(0)';
  }
  function goTo(i) {
    if (!st.n || st.animating) return;
    const start = st.pos || st.index;
    const end = nearest(start, i);
    const t0 = performance.now();
    st.animating = true;
    const step = now => {
      const t = Math.min(1, (now - t0) / O.transitionMs);
      st.pos = start + (end - start) * ease(t);
      render();
      if (t < 1 && st.running) requestAnimationFrame(step);
      else afterSnap(i);
    };
    requestAnimationFrame(step);
  }
  const next = () => st.n && goTo(mod(st.index + 1, st.n));
  const prev = () => st.n && goTo(mod(st.index - 1, st.n));

  function loop(t) {
    if (st.running && !st.dragging && !st.hovering && !st.animating && st.n) {
      const elapsed = t - st.startTime;
      prog.style.transform = `scaleX(${Math.min(1, elapsed / O.interval)})`;
      if (elapsed >= O.interval) next();
    }
    st.rafId = requestAnimationFrame(loop);
  }

  // 事件（只绑一次）
  $('mzaPrev').addEventListener('click', prev);
  $('mzaNext').addEventListener('click', next);
  viewport.addEventListener('keydown', e => {
    if (e.key === 'ArrowLeft') { prev(); e.preventDefault(); }
    if (e.key === 'ArrowRight') { next(); e.preventDefault(); }
  });
  viewport.addEventListener('pointerdown', e => {
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    e.preventDefault();
    st.dragging = true; st.pointerId = e.pointerId;
    viewport.setPointerCapture(e.pointerId);
    st.x0 = e.clientX; st.t0 = performance.now(); st.v = 0;
    if (st.running) st.pausedAt = performance.now();
  });
  viewport.addEventListener('pointermove', e => {
    if (st.dragging && e.pointerId === st.pointerId) {
      const dx = e.clientX - st.x0;
      const dt = Math.max(16, performance.now() - st.t0);
      st.v = dx / dt;
      st.pos = mod(st.index - dx / (st.slideW + O.gap), st.n);
      render();
    } else {
      const r = viewport.getBoundingClientRect();
      const ty = (((e.clientY - r.top) / r.height - .5) * -6).toFixed(3);
      const tx = (((e.clientX - r.left) / r.width - .5) * 6).toFixed(3);
      root.style.setProperty('--mzaTiltX', ty);
      root.style.setProperty('--mzaTiltY', tx);
      if (backdrop) {
        backdrop.style.setProperty('--mzaBgX', (tx * -1.4).toFixed(2) + 'px');
        backdrop.style.setProperty('--mzaBgY', (ty * -1.4).toFixed(2) + 'px');
      }
    }
  });
  const dragEnd = e => {
    if (!st.dragging || (e && e.pointerId !== st.pointerId)) return;
    st.dragging = false;
    try { if (st.pointerId != null) viewport.releasePointerCapture(st.pointerId); } catch (_) {}
    st.pointerId = null;
    if (st.pausedAt) { st.startTime += performance.now() - st.pausedAt; st.pausedAt = 0; }
    const target = Math.round(st.pos - Math.sign(st.v) * (Math.abs(st.v) > .18 ? .5 : 0));
    goTo(mod(target, st.n));
  };
  viewport.addEventListener('pointerup', dragEnd);
  viewport.addEventListener('pointercancel', dragEnd);
  root.addEventListener('mouseenter', () => { st.hovering = true; if (st.running) st.pausedAt = performance.now(); });
  root.addEventListener('mouseleave', () => {
    if (st.pausedAt) { st.startTime += performance.now() - st.pausedAt; st.pausedAt = 0; }
    st.hovering = false;
    root.style.setProperty('--mzaTiltX', '0');
    root.style.setProperty('--mzaTiltY', '0');
    if (backdrop) {
      backdrop.style.setProperty('--mzaBgX', '0px');
      backdrop.style.setProperty('--mzaBgY', '0px');
    }
  });
  bp.forEach(b => {
    const mq = window.matchMedia(b.mq);
    const apply = () => { Object.keys(b).forEach(k => { if (k !== 'mq') O[k] = b[k]; }); measure(); render(); };
    if (mq.addEventListener) mq.addEventListener('change', apply); else if (mq.addListener) mq.addListener(apply);
    if (mq.matches) apply();
  });
  if (window.ResizeObserver) new ResizeObserver(() => { measure(); render(); }).observe(viewport);
  $('mzaSet').addEventListener('click', () => { const it = st.items[st.index]; if (it) setWallpaper(it); });
  $('mzaDl').addEventListener('click', () => { const it = st.items[st.index]; if (it) downloadItem(it); });

  return {
    // 进入模式：数据就绪则构建并启动
    start() {
      if (!st.n) build();
      measure(); render(true);
      st.running = true;
      st.startTime = performance.now();
      cancelAnimationFrame(st.rafId);
      st.rafId = requestAnimationFrame(loop);
    },
    // 离开模式：停掉动画循环，避免后台空转
    stop() {
      st.running = false;
      cancelAnimationFrame(st.rafId);
    },
    // 数据刷新（换一批 / 筛选）后重建
    rebuild() { build(); },
    // 容器尺寸变化（侧边栏折叠 / 窗口缩放）后重新量宽
    measure() { measure(); render(); },
    hasData() { return st.n > 0; }
  };
})();
window.Mza = Mza;

// ============================================================
// 侧边栏状态（折叠 / 分类折叠 / 主题，均持久化）
// ============================================================
const SB_KEY = 'wall-sidebar-collapsed';
const CAT_KEY = 'wall-cat-open';
function collapsed() { return document.documentElement.getAttribute('data-sb') === 'collapsed'; }
function setSidebar(collapse) {
  document.documentElement.setAttribute('data-sb', collapse ? 'collapsed' : 'expanded');
  try { localStorage.setItem(SB_KEY, collapse ? '1' : '0'); } catch (e) {}
  hideNavTip();
  // 宽度动画结束后，轮播/翻页需重新量一次容器
  setTimeout(() => { if (window.Mza) Mza.measure(); syncStageBox(); }, 280);
}

/** 分类折叠 */
function setCatOpen(open) {
  $('catList').style.display = open ? '' : 'none';
  $('catSearchBox').style.display = open && !collapsed() ? '' : 'none';
  $('catCap').setAttribute('aria-expanded', String(open));
  try { localStorage.setItem(CAT_KEY, open ? '1' : '0'); } catch (e) {}
}

/** 分类搜索：按名称过滤相册项（展开态用） */
function filterCats(q) {
  const needle = q.trim().toLowerCase();
  $('catList').querySelectorAll('.sb-item[data-album]').forEach(it => {
    const name = (it.dataset.label || '').toLowerCase();
    it.style.display = !needle || name.includes(needle) ? '' : 'none';
  });
}

// ============================================================
// 导航同步（侧边栏 + 工具栏视图组）
// ============================================================
function syncNav() {
  // 侧边栏浏览模式
  $('modes').querySelectorAll('button[data-mode]').forEach(b => {
    b.setAttribute('aria-selected', String(b.dataset.mode === S.mode));
  });
  // 工具栏视图组
  $('viewSeg').querySelectorAll('button[data-mode]').forEach(b => {
    b.classList.toggle('on', b.dataset.mode === S.mode);
  });
}

function moveSlider() { syncNav(); }

/** 收起态 Tooltip */
let tipHideTimer = 0;
function showNavTip(el) {
  const tip = $('sbTip');
  if (!el || !tip || !collapsed()) return;
  clearTimeout(tipHideTimer);
  tip.innerHTML = escapeHtml(el.dataset.label || '') + (el.dataset.count ? `<span class="n">${el.dataset.count}</span>` : '');
  const r = el.getBoundingClientRect();
  tip.style.left = (r.right + 12) + 'px';
  tip.style.top = (r.top + r.height / 2 - 15) + 'px';
  tip.classList.add('on');
}
function hideNavTip() {
  const tip = $('sbTip');
  if (tip) tip.classList.remove('on');
}

function switchMode(mode, silent) {
  S.mode = mode;
  syncNav(!!silent === false);

  $('wallView').style.display = mode === 'wall' ? '' : 'none';
  $('flipView').classList.toggle('on', mode === 'flip');
  $('cardsView').classList.toggle('on', mode === 'cards');
  $('carouselView').classList.toggle('on', mode === 'carousel');
  document.body.style.overflow = (mode === 'flip' || mode === 'carousel') ? 'hidden' : '';
  $('flipHint').style.opacity = mode === 'flip' ? 1 : 0;

  if (mode === 'cards') {
    Mza.stop();
    renderCards();
  } else if (mode === 'carousel') {
    stopAuto();
    if (!Mza.hasData() && !S.items.length) {
      loadMore(S.generations).then(() => Mza.start());
    } else {
      Mza.start();
    }
  } else if (mode === 'flip') {
    Mza.stop();
    syncStageBox();
    if (!S.items.length) {
      loadMore(S.generations).then(() => { flipRefresh(); });
    } else {
      flipRefresh();
      requestAnimationFrame(() => { syncStageBox(); layoutStage(); });
    }
    setTimeout(() => { $('flipHint').style.opacity = 0; }, 3200);
  } else {
    Mza.stop();
    stopAuto();
  }

  if (!silent) {
    const u = new URL(location.href);
    u.hash = mode;
    history.replaceState(null, '', u);
  }
}

// 浏览模式：侧边栏 + 工具栏视图组共用
function onModeClick(e) {
  const b = e.target.closest('button[data-mode]');
  if (!b) return;
  switchMode(b.dataset.mode);
}
$('modes').addEventListener('click', onModeClick);
$('viewSeg').addEventListener('click', onModeClick);

// 侧边栏项：收起态 hover/focus 显示 Tooltip
(function initSidebarTips() {
  const bind = (el) => {
    el.addEventListener('mouseenter', () => showNavTip(el));
    el.addEventListener('focus', () => showNavTip(el));
    el.addEventListener('mouseleave', hideNavTip);
    el.addEventListener('blur', hideNavTip);
  };
  $('gnav').querySelectorAll('.sb-item').forEach(bind);
  new MutationObserver(muts => {
    muts.forEach(m => m.addedNodes.forEach(n => {
      if (n.nodeType === 1 && n.classList.contains('sb-item')) bind(n);
    }));
  }).observe($('catList'), { childList: true });
})();

// 折叠 / 展开
$('sbToggle').addEventListener('click', () => {
  setSidebar(!collapsed());
  // 展开后搜索框按分类折叠状态显示
  if (!collapsed()) $('catSearchBox').style.display = $('catCap').getAttribute('aria-expanded') === 'true' ? '' : 'none';
});

// 分类折叠
$('catCap').addEventListener('click', () => setCatOpen($('catCap').getAttribute('aria-expanded') !== 'true'));
// 分类搜索
$('catSearch').addEventListener('input', (e) => filterCats(e.target.value));

// 其他入口
$('navApiHome').addEventListener('click', () => { location.href = './'; });
$('navToTop').addEventListener('click', () => window.scrollTo({ top: 0, behavior: REDUCE_MOTION ? 'auto' : 'smooth' }));

// 移动端抽屉
function openDrawer(open) {
  document.documentElement.classList.toggle('sb-drawer-open', open);
  $('sbScrim').classList.toggle('on', open);
}
// ☰：移动端开抽屉；桌面端折叠/展开侧栏（API 风格顶栏菜单键）
$('menuBtn').addEventListener('click', () => {
  if (window.innerWidth <= 860) openDrawer(true);
  else setSidebar(!collapsed());
});
$('sbScrim').addEventListener('click', () => openDrawer(false));

// ============================================================
// 筛选交互
// ============================================================
$('catList').addEventListener('click', (e) => {
  const c = e.target.closest('.sb-item[data-album]');
  if (!c) return;
  S.album = c.dataset.album || '';
  $('catList').querySelectorAll('.sb-item[data-album]').forEach(x => {
    x.setAttribute('aria-selected', String(x === c));
  });
  FLIP.i = 0;
  syncURL();
  reload();
  openDrawer(false);
});

$('orientSeg').addEventListener('click', (e) => {
  const b = e.target.closest('button');
  if (!b) return;
  S.orientation = b.dataset.o;
  $('orientSeg').querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b));
  FLIP.i = 0;
  syncURL();
  reload();
});

$('shuffleBtn').addEventListener('click', () => {
  S.seed = Math.floor(Math.random() * 999999) + 1;
  FLIP.i = 0;
  reload();
  toast('已换一批顺序');
});

// 排序（调用后端 sort 参数）
$('sortSeg').addEventListener('click', (e) => {
  const b = e.target.closest('button[data-sort]');
  if (!b || b.classList.contains('on')) return;
  S.sort = b.dataset.sort;
  $('sortSeg').querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b));
  FLIP.i = 0;
  syncURL();
  reload();
  toast('排序：' + b.textContent);
});

// 搜索当前已加载壁纸（客户端过滤，不触发网络）—— 顶栏与工具栏两个入口共享
function applyWallSearch(q) {
  q = (q || '').trim().toLowerCase();
  let shown = 0;
  grid.querySelectorAll('.tile:not(.skel)').forEach(tile => {
    const hit = !q || tile.dataset.name.includes(q) || tile.dataset.album.includes(q);
    tile.style.display = hit ? '' : 'none';
    if (hit) shown++;
  });
  if (q) {
    feedEnd.style.display = 'flex';
    feedEnd.textContent = `找到 ${shown} 张（在已加载的 ${S.items.length} 张中搜索）`;
  } else {
    endFeed();
  }
}
$('wallSearch').addEventListener('input', (e) => {
  applyWallSearch(e.target.value);
  $('navSearch').value = e.target.value;   // 两入口同步
});
$('navSearch').addEventListener('input', (e) => {
  applyWallSearch(e.target.value);
  $('wallSearch').value = e.target.value;
});
$('navSearchForm').addEventListener('submit', (e) => {
  e.preventDefault();
  $('navSearch').blur();
  if (S.mode !== 'wall') switchMode('wall');
});

// 主题切换（与首页共享 localStorage + 同款 .tt 开关）—— checked=深色，CSS 动画由 .tt-input:checked 驱动
(function initTheme() {
  const box = $('themeToggle');
  function apply(t) {
    document.documentElement.setAttribute('data-theme', t);
    if (box) box.checked = (t === 'dark');
  }
  // init() 在下方会把 data-theme 按存储值设好，这里先对齐勾选态
  apply(document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark');
  if (box) box.addEventListener('change', () => {
    const next = box.checked ? 'dark' : 'light';
    apply(next);
    try { localStorage.setItem('wp-theme-v1', next); } catch (e) {}
    window.dispatchEvent(new Event('wp-theme-change'));
  });
})();

function syncURL() {
  const u = new URL(location.href);
  S.album ? u.searchParams.set('album', S.album) : u.searchParams.delete('album');
  S.orientation ? u.searchParams.set('orientation', S.orientation) : u.searchParams.delete('orientation');
  S.sort !== 'random' ? u.searchParams.set('sort', S.sort) : u.searchParams.delete('sort');
  u.hash = S.mode;
  history.replaceState(null, '', u);
}

// ============================================================
// 启动
// ============================================================
(function init() {
  // 主题：与首页共享 wp-theme-v1；本页默认深色
  let theme = 'dark';
  try { theme = localStorage.getItem('wp-theme-v1') || 'dark'; } catch (e) {}
  document.documentElement.setAttribute('data-theme', theme === 'light' ? 'light' : 'dark');
  const tb = $('themeToggle'); if (tb) tb.checked = (theme !== 'light');

  // 侧边栏折叠状态（持久化）
  let sbCollapsed = false;
  let catOpen = true;
  try {
    sbCollapsed = localStorage.getItem(SB_KEY) === '1';
    catOpen = localStorage.getItem(CAT_KEY) !== '0';
  } catch (e) {}
  document.documentElement.setAttribute('data-sb', sbCollapsed ? 'collapsed' : 'expanded');
  setCatOpen(catOpen);
  if (sbCollapsed) hideNavTip();

  // 从 URL 恢复筛选状态（可分享 / 可收藏）
  const sp = new URLSearchParams(location.search);
  S.album = sp.get('album') || '';
  S.orientation = sp.get('orientation') || '';
  S.sort = ['random', 'new', 'name'].includes(sp.get('sort')) ? sp.get('sort') : 'random';
  S.seed = Math.floor(Math.random() * 999999) + 1;
  if (S.orientation) {
    $('orientSeg').querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.o === S.orientation));
  }
  $('sortSeg').querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.sort === S.sort));

  loadAlbums();
  reload();
  checkAgent();

  if (window.matchMedia('(hover: none)').matches) {
    $('flipHint').textContent = '左右滑动翻页';
  }

  const hash = location.hash.replace('#', '');
  const startMode = ['flip', 'cards', 'carousel', 'wall'].includes(hash) ? hash : 'wall';
  switchMode(startMode, true);
  requestAnimationFrame(moveSlider);
  window.addEventListener('load', moveSlider);

  // 定时探活代理（换壁纸按钮的可用态）
  setInterval(checkAgent, 20000);
})();
</script>

<!-- ================= 回到顶部 =================
     From Uiverse.io by waliddu001 - https://uiverse.io/waliddu001/orange-panther-33
     MIT License, Copyright (c) vinodjangid07 (Vinod Jangid), waliddu001 -->
<button class="ubtn off" id="toTop" type="button" aria-label="回到页面顶部" title="回到顶部">
  <svg viewBox="0 0 384 512" aria-hidden="true" focusable="false">
    <path d="M214.6 41.4c-12.5-12.5-32.8-12.5-45.3 0l-160 160c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L160 141.2V448c0 17.7 14.3 32 32 32s32-14.3 32-32V141.2L329.4 246.6c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3l-160-160z"></path>
  </svg>
</button>
<script>
(function () {
  var b = document.getElementById('toTop');
  if (!b) return;
  var smooth = !matchMedia('(prefers-reduced-motion: reduce)').matches;
  var on = function () {
    // 翻页模式会锁 body 滚动，此时按钮无意义，直接收起
    var locked = document.body.style.overflow === 'hidden';
    b.classList.toggle('off', locked || window.scrollY < window.innerHeight * 1.2);
  };
  window.addEventListener('scroll', on, { passive: true });
  b.addEventListener('click', function () {
    window.scrollTo({ top: 0, behavior: smooth ? 'smooth' : 'auto' });
  });
  // 模式切换会改 body.overflow：用 MutationObserver 监听 style 变化，事件驱动零轮询
  if (window.MutationObserver) {
    new MutationObserver(on).observe(document.body, { attributes: true, attributeFilter: ['style'] });
  }
  on();
})();
</script>
<script>
/* Apple Liquid Glass 胶囊导航：药丸跟随 / 光锥 / 键盘可用；三个入口外链跳转 */
(function () {
  var nav  = document.getElementById('lgNav');
  if (!nav) return;
  var items = document.getElementById('lgItems');
  var pill  = document.getElementById('lgPill');
  var glare = document.getElementById('lgGlare');
  var btns  = [].slice.call(nav.querySelectorAll('.lg-btn'));
  var base  = nav.querySelector('.lg-btn.active') || btns[0];
  var current = base;
  function place(btn, smooth) {
    if (!btn) return;
    if (!smooth) pill.style.transition = 'none';
    pill.style.width = btn.offsetWidth + 'px';
    pill.style.transform = 'translateX(' + btn.offsetLeft + 'px)';
    if (!smooth) { void pill.offsetWidth; pill.style.transition = ''; }
  }
  function highlight(btn) {
    btns.forEach(function (b) { b.classList.toggle('on', b === btn); });
    current = btn;
    place(btn, true);
  }
  btns.forEach(function (b) {
    b.addEventListener('mouseenter', function () { highlight(b); });
    b.addEventListener('focus', function () { highlight(b); });
  });
  nav.addEventListener('mouseleave', function () { highlight(base); });
  items.addEventListener('focusout', function (e) {
    if (!items.contains(e.relatedTarget)) highlight(base);
  });
  items.addEventListener('scroll', function () { place(current, false); }, { passive: true });
  nav.addEventListener('mousemove', function (e) {
    var r = nav.getBoundingClientRect();
    glare.style.setProperty('--x', (e.clientX - r.left) + 'px');
    glare.style.setProperty('--y', (e.clientY - r.top) + 'px');
  });
  function measure() { place(current, false); }
  highlight(base);
  requestAnimationFrame(measure);
  window.addEventListener('load', measure);
  window.addEventListener('resize', measure);
})();
</script>
</body>
</html>
