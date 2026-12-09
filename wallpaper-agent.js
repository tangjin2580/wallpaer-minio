#!/usr/bin/env node
/**
 * 壁纸一键换 —— 本地代理（网页 → 本机系统 API 的唯一桥梁）
 *
 * 为什么需要它：
 *   浏览器沙箱禁止网页 JS 执行本地命令 / 写系统配置，所以纯网页不可能换桌面壁纸。
 *   但浏览器允许网页向 localhost 发 HTTP 请求，于是把「调系统 API」这件事
 *   交给一个跑在本机的常驻小代理来做：
 *
 *     网页按钮 → fetch('http://127.0.0.1:5899/set') → 本代理下载图片 → 调系统命令 → 壁纸更换
 *
 * 设计要点：
 *   1. 零依赖，只用 Node 内置模块，拷过去 node wallpaper-agent.js 就能跑（Node ≥ 18）
 *   2. 只监听 127.0.0.1，物理上不对局域网暴露
 *   3. 跨平台自动识别：macOS / Windows / Linux(GNOME·KDE·XFCE·MATE·通用 feh)
 *   4. 每种平台都有多级降级方案，失败时给出可执行的人话指引（尤其 macOS 的辅助功能权限）
 *   5. 壁纸文件落在 ~/.wallpaper-agent/wallpapers/ 并自动轮转保留最近若干张
 *      ——不能放 /tmp：系统桌面会持续引用这个文件，被清理掉壁纸就没了
 *
 * 环境变量：
 *   WALLPAPER_AGENT_PORT    端口，默认 5899
 *   WALLPAPER_AGENT_ORIGIN  允许的 CORS 源，默认 '*'（调试方便；正式用建议写死你的页面地址）
 *   WALLPAPER_AGENT_TOKEN   可选口令，设置后需在请求头带 x-wallpaper-token
 *   WALLPAPER_AGENT_KEEP    壁纸文件保留张数，默认 30
 *
 * ⚠️ 安全提醒：默认对所有来源开放 CORS，意味着你本机浏览器访问的任何网页都能请求它换壁纸。
 *    生产/长期使用时请把 WALLPAPER_AGENT_ORIGIN 写死成你自己的页面地址，或设置 TOKEN。
 */

'use strict';

const http = require('node:http');
const { execFile, exec } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { promisify } = require('node:util');

const execFileAsync = promisify(execFile);
const execAsync = promisify(exec);

// ────────────────────────────────────────────────────────────
// 配置
// ────────────────────────────────────────────────────────────
const PORT = parseInt(process.env.WALLPAPER_AGENT_PORT || '5899', 10);
const HOST = '127.0.0.1'; // 只绑回环地址，绝不对外暴露
const ALLOW_ORIGIN = process.env.WALLPAPER_AGENT_ORIGIN || '*';
const TOKEN = process.env.WALLPAPER_AGENT_TOKEN || '';
const KEEP_LAST = parseInt(process.env.WALLPAPER_AGENT_KEEP || '30', 10);
const STORE_DIR = path.join(os.homedir(), '.wallpaper-agent', 'wallpapers');

const MAX_BODY = 1 << 20; // 1MB，请求体上限，防止被塞垃圾
const DOWNLOAD_TIMEOUT_MS = 30000;

// ────────────────────────────────────────────────────────────
// 通用小工具
// ────────────────────────────────────────────────────────────

/** 判断某个命令是否存在 */
async function hasBin(name) {
  try {
    await execAsync(process.platform === 'win32' ? `where ${name}` : `command -v ${name}`);
    return true;
  } catch {
    return false;
  }
}

/** 按 Content-Type / URL 推断图片扩展名 */
function guessExt(contentType, url) {
  const map = {
    'image/jpeg': '.jpg',
    'image/jpg': '.jpg',
    'image/png': '.png',
    'image/webp': '.webp',
    'image/gif': '.gif',
    'image/bmp': '.bmp',
  };
  const key = (contentType || '').split(';')[0].trim().toLowerCase();
  if (map[key]) return map[key];
  try {
    const ext = path.extname(new URL(url).pathname).toLowerCase();
    if (['.jpg', '.jpeg', '.png', '.webp', '.gif', '.bmp'].includes(ext)) return ext;
  } catch {
    /* URL 解析失败就用默认 */
  }
  return '.jpg';
}

/** 确保壁纸存放目录存在 */
function ensureStoreDir() {
  fs.mkdirSync(STORE_DIR, { recursive: true });
  return STORE_DIR;
}

/** 轮转清理：只保留最近 KEEP_LAST 张，避免目录无限膨胀 */
function rotateOldWallpapers() {
  try {
    const files = fs
      .readdirSync(STORE_DIR)
      .map((f) => ({ f, t: fs.statSync(path.join(STORE_DIR, f)).mtimeMs }))
      .sort((a, b) => b.t - a.t);
    for (const { f } of files.slice(KEEP_LAST)) {
      fs.unlinkSync(path.join(STORE_DIR, f));
    }
  } catch {
    /* 清理失败无所谓，不影响主流程 */
  }
}

/** 下载图片到本地并返回绝对路径 */
async function downloadToTemp(imageUrl) {
  ensureStoreDir();

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), DOWNLOAD_TIMEOUT_MS);
  let res;
  try {
    res = await fetch(imageUrl, { redirect: 'follow', signal: controller.signal });
  } finally {
    clearTimeout(timer);
  }

  if (!res.ok) throw new Error(`下载失败：HTTP ${res.status}`);

  const buf = Buffer.from(await res.arrayBuffer());
  if (!buf.length) throw new Error('下载到空文件');

  const ext = guessExt(res.headers.get('content-type'), imageUrl);
  const file = path.join(STORE_DIR, `wallpaper_${Date.now()}${ext}`);
  fs.writeFileSync(file, buf);
  rotateOldWallpapers();
  return file;
}

// ────────────────────────────────────────────────────────────
// 平台实现：macOS
//
// 重要经验：官方推荐的 osascript → System Events 方案，在没有「辅助功能」授权时
// 不会报错、而是把 AppleEvent 挂到超时（实测卡满 2 分钟报 -1712），体验极差。
// 因此这里把「直接改 Dock 壁纸数据库 + 重启 Dock」提为首选：零授权、秒生效。
// ────────────────────────────────────────────────────────────

const MAC_DB = path.join(os.homedir(), 'Library/Application Support/Dock/desktoppicture.db');

// data 表里凡是「看起来像图片路径」的行，就是各桌面/空间的当前壁纸
const MAC_IMG_LIKE =
  "value LIKE '%.jpg' OR value LIKE '%.jpeg' OR value LIKE '%.png' OR " +
  "value LIKE '%.webp' OR value LIKE '%.gif' OR value LIKE '%.bmp' OR " +
  "value LIKE '%.heic' OR value LIKE '%.tiff'";

/** 绝对路径 → macOS Dock 偏好的 ~ 家目录相对写法 */
function toTildePath(p) {
  const home = os.homedir();
  return p.startsWith(home) ? '~' + p.slice(home.length) : p;
}

/** ~ 写法 → 绝对路径 */
function expandTilde(p) {
  return p.startsWith('~/') ? path.join(os.homedir(), p.slice(2)) : p;
}

/** 单引号转义，防止路径里的引号破坏 SQL 字符串 */
function sqlEscape(s) {
  return s.replace(/'/g, "''");
}

/**
 * 读取 macOS 当前壁纸路径（走数据库，无需授权、毫秒级）
 * 失败返回空串
 */
async function macCurrentPicture() {
  if (fs.existsSync(MAC_DB) && (await hasBin('sqlite3'))) {
    try {
      const { stdout } = await execFileAsync(
        'sqlite3',
        [MAC_DB, `SELECT value FROM data WHERE ${MAC_IMG_LIKE} LIMIT 1;`],
        { timeout: 10000 }
      );
      const v = stdout.trim();
      if (v) return expandTilde(v);
    } catch {
      /* 读不到就返回空串 */
    }
  }
  return '';
}

async function macSet(file) {
  const base = path.basename(file);
  const tildePath = toTildePath(file);

  // 方案 1：改 Dock 壁纸数据库 + 重启 Dock
  // 无需任何系统授权，一次 UPDATE 把所有桌面/空间都指向新图，实测可靠
  if (fs.existsSync(MAC_DB) && (await hasBin('sqlite3'))) {
    try {
      await execFileAsync(
        'sqlite3',
        [MAC_DB, `UPDATE data SET value = '${sqlEscape(tildePath)}' WHERE ${MAC_IMG_LIKE};`],
        { timeout: 10000 }
      );
      await execFileAsync('killall', ['Dock'], { timeout: 10000 }).catch(() => {});
      const after = await macCurrentPicture();
      if (after.includes(base)) {
        return { ok: true, method: 'macOS 壁纸数据库（免授权，已重启 Dock）', current: after };
      }
    } catch {
      /* 落到方案 2 */
    }
  }

  // 方案 2：System Events（官方做法，但需「辅助功能」授权）
  // 必须设短超时，否则没授权时会硬挂 2 分钟
  try {
    await execFileAsync(
      'osascript',
      ['-e', `tell application "System Events" to tell every desktop to set picture to "${file}"`],
      { timeout: 15000 }
    );
    const after = await macCurrentPicture();
    if (after.includes(base)) {
      return { ok: true, method: 'macOS System Events', current: after };
    }
  } catch {
    /* 落到方案 3 */
  }

  // 方案 3：Finder（老系统兼容，新系统多数已失效但不试白不试）
  try {
    await execFileAsync(
      'osascript',
      ['-e', `tell application "Finder" to set desktop picture to POSIX file "${file}"`],
      { timeout: 15000 }
    );
    const after = await macCurrentPicture();
    if (after.includes(base)) {
      return { ok: true, method: 'macOS Finder', current: after };
    }
  } catch {
    /* 继续返回错误 */
  }

  return {
    ok: false,
    error:
      'macOS 换壁纸失败。请用系统自带的 sqlite3 检查 ~/Library/Application Support/Dock/desktoppicture.db 是否可读写；' +
      '若数据库被占用，可尝试注销重登录后重试。',
  };
}

// ────────────────────────────────────────────────────────────
// 平台实现：Windows
// ────────────────────────────────────────────────────────────

async function winSet(file) {
  // PowerShell 单引号字符串里，路径中的反斜杠无需转义；只需把单引号翻倍
  const safePath = file.replace(/'/g, "''");
  const ps = `
Add-Type -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
public class WallpaperAgentNative {
  [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
  public static extern bool SystemParametersInfo(uint uAction, uint uParam, string lpvParam, uint fuWinIni);
}
"@
$ok = [WallpaperAgentNative]::SystemParametersInfo(0x0014, 0, '${safePath}', 3)
if (-not $ok) { Write-Error "SystemParametersInfo failed"; exit 1 }
`;
  try {
    await execFileAsync(
      'powershell',
      ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', ps],
      { windowsHide: true }
    );
    return { ok: true, method: 'Windows SystemParametersInfo(SPI_SETDESKWALLPAPER)', current: file };
  } catch (e) {
    return { ok: false, error: `Windows 换壁纸失败：${e.message}` };
  }
}

// ────────────────────────────────────────────────────────────
// 平台实现：Linux
// ────────────────────────────────────────────────────────────

async function linuxSet(file) {
  // 没有图形会话就不要白试了，gsettings 之类一定会失败
  if (!process.env.DISPLAY && !process.env.WAYLAND_DISPLAY) {
    return {
      ok: false,
      error:
        '未检测到图形会话（DISPLAY / WAYLAND_DISPLAY 为空）。换壁纸必须在已登录的桌面环境会话里运行本代理，SSH 远程跑是不行的。',
    };
  }

  const de = (process.env.XDG_CURRENT_DESKTOP || '').toLowerCase();
  const uri = `file://${encodeURI(file)}`;

  try {
    //GNOME 系：GNOME / Unity / Pantheon / Pop!_OS COSMIC
    if (
      /gnome|unity|pantheon|pop|cosmic/.test(de) &&
      (await hasBin('gsettings'))
    ) {
      await execAsync(`gsettings set org.gnome.desktop.background picture-uri "${uri}"`);
      await execAsync(`gsettings set org.gnome.desktop.background picture-uri-dark "${uri}"`).catch(() => {});
      await execAsync(`gsettings set org.gnome.desktop.background picture-options zoom`).catch(() => {});
      return { ok: true, method: 'gsettings（GNOME 系）', current: file };
    }

    // KDE Plasma
    if (/kde|plasma/.test(de) && (await hasBin('plasma-apply-wallpaperimage'))) {
      await execAsync(`plasma-apply-wallpaperimage "${file}"`);
      return { ok: true, method: 'plasma-apply-wallpaperimage（KDE）', current: file };
    }

    // XFCE
    if (/xfce/.test(de) && (await hasBin('xfconf-query'))) {
      const { stdout } = await execAsync(
        `xfconf-query -c xfce4-desktop -l | grep -E "last-image$|image-path$"`
      ).catch(() => ({ stdout: '' }));
      const props = stdout.split('\n').map((s) => s.trim()).filter(Boolean);
      if (!props.length) return { ok: false, error: 'XFCE 下没找到壁纸属性，无法设置' };
      for (const p of props) {
        await execAsync(`xfconf-query -c xfce4-desktop -p "${p}" -s "${file}"`);
      }
      return { ok: true, method: 'xfconf-query（XFCE）', current: file };
    }

    // MATE
    if (/mate/.test(de) && (await hasBin('gsettings'))) {
      await execAsync(`gsettings set org.mate.background picture-filename "${file}"`);
      return { ok: true, method: 'gsettings（MATE）', current: file };
    }

    // 通用兜底：feh
    if (await hasBin('feh')) {
      await execAsync(`feh --bg-scale "${file}"`);
      return { ok: true, method: 'feh（通用 X11）', current: file };
    }

    return {
      ok: false,
      error: `未能识别的 Linux 桌面环境：${de || '未知'}。请安装 feh（sudo apt install feh）作为兜底，或告诉我你的桌面环境我来补分支。`,
    };
  } catch (e) {
    return { ok: false, error: `Linux 换壁纸失败：${e.message}` };
  }
}

// ────────────────────────────────────────────────────────────
// 平台分发
// ────────────────────────────────────────────────────────────

async function setWallpaper(file) {
  switch (process.platform) {
    case 'darwin':
      return macSet(file);
    case 'win32':
      return winSet(file);
    case 'linux':
      return linuxSet(file);
    default:
      return { ok: false, error: `不支持的操作系统：${process.platform}` };
  }
}

async function getCurrentWallpaper() {
  if (process.platform === 'darwin') {
    const p = await macCurrentPicture();
    return p || null;
  }
  return null; // Windows / Linux 读取实现收益不大，暂不支持
}

// ════════════════════════════════════════════════════════════
// 自动安装 / 卸载 / 开机自启 / URL 协议
//
// 存在的意义：
//   光有一个 node 脚本，用户每次开机都得手动敲命令，换台机器又忘了 —— 代理没跑，
//   网页上的「设为桌面壁纸」按钮就是灰的。所以这里做成「装一次，永远不用管」：
//
//     ① 把 agent 拷到固定目录（避免用户挪动原文件后失效）
//     ② 注册开机自启 / 登录自启（launchd / systemd --user / Windows 任务计划）
//     ③ 注册 wallpaper:// 协议
//        —— 即便常驻服务崩了或被关掉，浏览器也能靠它把代理重新拉起来
// ════════════════════════════════════════════════════════════

const APP_NAME = 'WallpaperAgent';
const SCHEME = 'wallpaper';

/** agent 的固定安放目录（安装时从原位置拷过来） */
function installDir() {
  const home = os.homedir();
  switch (process.platform) {
    case 'darwin':
      return path.join(home, 'Library', 'Application Support', APP_NAME);
    case 'win32':
      return path.join(home, 'AppData', 'Local', APP_NAME);
    default:
      return path.join(home, '.local', 'share', APP_NAME.toLowerCase());
  }
}

function agentPath() {
  return path.join(installDir(), 'wallpaper-agent.js');
}

function logPath() {
  return path.join(installDir(), 'agent.log');
}

/** 当前这份脚本自身是否已经安放到位 */
function isInstalledInPlace() {
  try {
    return fs.realpathSync(process.argv[1]) === fs.realpathSync(agentPath());
  } catch {
    return false;
  }
}

function ensureDir(p) {
  fs.mkdirSync(p, { recursive: true });
}

/** 打印带步骤感的日志 */
function step(n, total, msg) {
  console.log(`  [${n}/${total}] ${msg}`);
}

// ── macOS ───────────────────────────────────────────────────

function macPlistPath() {
  return path.join(os.homedir(), 'Library', 'LaunchAgents', `com.${APP_NAME.toLowerCase()}.plist`);
}

function macPlistContent(target) {
  const env = {};
  if (process.env.WALLPAPER_AGENT_ORIGIN) env.WALLPAPER_AGENT_ORIGIN = process.env.WALLPAPER_AGENT_ORIGIN;
  if (process.env.WALLPAPER_AGENT_TOKEN) env.WALLPAPER_AGENT_TOKEN = process.env.WALLPAPER_AGENT_TOKEN;
  const envXml = Object.entries(env)
    .map(([k, v]) => `      <key>${k}</key>\n      <string>${v}</string>`)
    .join('\n');

  return `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>com.${APP_NAME.toLowerCase()}</string>
  <key>ProgramArguments</key>
  <array>
    <string>${process.execPath}</string>
    <string>${target}</string>
  </array>
${envXml ? `  <key>EnvironmentVariables</key>\n  <dict>\n${envXml}\n  </dict>\n` : ''}  <key>RunAtLoad</key>
  <true/>
  <key>KeepAlive</key>
  <true/>
  <key>StandardOutPath</key>
  <string>${logPath()}</string>
  <key>StandardErrorPath</key>
  <string>${logPath()}</string>
</dict>
</plist>
`;
}

/**
 * macOS 的 URL scheme 必须挂在一个 .app bundle 上，光有脚本注册不了。
 * 所以这里现场搭一个最小可用 bundle：一个 Info.plist + 一个转发给 node 的 shell 脚本。
 */
function macAppBundlePath() {
  return path.join(os.homedir(), 'Applications', `${APP_NAME}.app`);
}

async function macRegisterScheme(target) {
  const app = macAppBundlePath();
  const macos = path.join(app, 'Contents', 'MacOS');
  ensureDir(macos);

  fs.writeFileSync(
    path.join(app, 'Contents', 'Info.plist'),
    `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>CFBundleName</key><string>${APP_NAME}</string>
  <key>CFBundleDisplayName</key><string>壁纸一键换</string>
  <key>CFBundleIdentifier</key><string>com.${APP_NAME.toLowerCase()}</string>
  <key>CFBundleVersion</key><string>1.0</string>
  <key>CFBundlePackageType</key><string>APPL</string>
  <key>CFBundleExecutable</key><string>${APP_NAME}</string>
  <key>LSUIElement</key><true/>
  <key>CFBundleURLTypes</key>
  <array>
    <dict>
      <key>CFBundleURLName</key><string>com.${APP_NAME.toLowerCase()}.url</string>
      <key>CFBundleURLSchemes</key>
      <array><string>${SCHEME}</string></array>
    </dict>
  </array>
</dict>
</plist>
`
  );

  const launcher = path.join(macos, APP_NAME);
  fs.writeFileSync(
    launcher,
    `#!/bin/bash\n# 被 wallpaper:// 唤起时执行，把 URL 原样交给 agent\nexec "${process.execPath}" "${target}" --handle-url "$1"\n`
  );
  fs.chmodSync(launcher, 0o755);

  // 让 LaunchServices 立刻认账，否则要等到重启才生效
  try {
    await execAsync(
      `/System/Library/Frameworks/CoreServices.framework/Frameworks/LaunchServices.framework/Support/lsregister -R -f "${app}"`
    );
  } catch {
    /* lsregister 失败不致命，首次使用时系统会自己发现 */
  }
  return app;
}

async function macInstall(target) {
  step(1, 3, '写入 LaunchAgent（登录即启动 + 崩溃自动拉起）');
  const dir = path.dirname(macPlistPath());
  ensureDir(dir);
  fs.writeFileSync(macPlistPath(), macPlistContent(target));

  step(2, 3, '注册 wallpaper:// 协议');
  const app = await macRegisterScheme(target);

  step(3, 3, '启动服务');
  try {
    await execAsync(`launchctl unload -w "${macPlistPath()}" 2>/dev/null; launchctl load -w "${macPlistPath()}"`);
  } catch (e) {
    console.log(`    ⚠️ launchctl 加载失败：${e.message}`);
  }
  return app;
}

async function macUninstall() {
  try {
    await execAsync(`launchctl unload -w "${macPlistPath()}"`);
  } catch { /* 本来就没加载 */ }
  for (const p of [macPlistPath(), macAppBundlePath()]) {
    if (p && fs.existsSync(p)) fs.rmSync(p, { recursive: true, force: true });
  }
}

// ── Windows ─────────────────────────────────────────────────

async function winInstall(target) {
  const cmd = (args) => execAsync(`reg ${args}`);
  const nodeExe = process.execPath.replace(/"/g, '\\"');

  step(1, 3, '写入 URL 协议表项 wallpaper://');
  await cmd(`add "HKCU\\Software\\Classes\\${SCHEME}" /ve /d "URL:Wallpaper Agent Protocol" /f`);
  await cmd(`add "HKCU\\Software\\Classes\\${SCHEME}" /v "URL Protocol" /d "" /f`);
  await cmd(
    `add "HKCU\\Software\\Classes\\${SCHEME}\\shell\\open\\command" /ve /d "\\"${nodeExe}\\" \\"${target}\\" --handle-url \\"%1\\"" /f`
  );

  step(2, 3, '注册登录自启（任务计划，隐藏窗口）');
  const taskXml = `<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <Triggers><LogonTrigger><Enabled>true</Enabled></LogonTrigger></Triggers>
  <Settings>
    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <StartWhenAvailable>true</StartWhenAvailable>
    <RestartOnFailure><Count>3</Count><Interval>PT1M</Interval></RestartOnFailure>
    <ExecutionTimeLimit>PT0S</ExecutionTimeLimit>
  </Settings>
  <Actions><Exec><Command>"${process.execPath}"</Command><Arguments>"${target}"</Arguments></Exec></Actions>
</Task>`;
  const xmlPath = path.join(installDir(), 'task.xml');
  // UTF-16LE + BOM，schtasks 才认
  fs.writeFileSync(xmlPath, '\uFEFF' + taskXml, { encoding: 'utf16le' });
  try {
    await execAsync(`schtasks /create /tn "${APP_NAME}" /xml "${xmlPath}" /f`);
  } catch (e) {
    console.log(`    ⚠️ 计划任务创建失败（可忽略，服务仍能手动启动）：${e.message}`);
  }

  step(3, 3, '启动任务');
  try {
    await execAsync(`schtasks /run /tn "${APP_NAME}"`);
  } catch { /* 有的系统立刻 run 会失败，登录时也会自己起来 */ }
}

async function winUninstall() {
  await execAsync(`reg delete "HKCU\\Software\\Classes\\${SCHEME}" /f`).catch(() => {});
  await execAsync(`schtasks /delete /tn "${APP_NAME}" /f`).catch(() => {});
}

// ── Linux ───────────────────────────────────────────────────

function linuxUnitPath() {
  return path.join(os.homedir(), '.config', 'systemd', 'user', `${APP_NAME.toLowerCase()}.service`);
}

async function linuxInstall(target) {
  step(1, 3, '写入 systemd user unit');
  const unitPath = linuxUnitPath();
  ensureDir(path.dirname(unitPath));
  const envLines = [];
  if (process.env.WALLPAPER_AGENT_ORIGIN) envLines.push(`Environment=WALLPAPER_AGENT_ORIGIN=${process.env.WALLPAPER_AGENT_ORIGIN}`);
  if (process.env.WALLPAPER_AGENT_TOKEN) envLines.push(`Environment=WALLPAPER_AGENT_TOKEN=${process.env.WALLPAPER_AGENT_TOKEN}`);

  fs.writeFileSync(
    unitPath,
    `[Unit]
Description=Wallpaper Agent (网页一键换桌面壁纸)
After=graphical-session.target

[Service]
ExecStart=${process.execPath} ${target}
Restart=always
RestartSec=3
${envLines.join('\n')}

[Install]
WantedBy=default.target
`
  );

  step(2, 3, '注册 x-scheme-handler/wallpaper');
  const appsDir = path.join(os.homedir(), '.local', 'share', 'applications');
  ensureDir(appsDir);
  const desktopFile = path.join(appsDir, `${APP_NAME.toLowerCase()}.desktop`);
  fs.writeFileSync(
    desktopFile,
    `[Desktop Entry]
Type=Application
Name=${APP_NAME}
Exec=${process.execPath} ${target} --handle-url %u
Terminal=false
NoDisplay=true
MimeType=x-scheme-handler/${SCHEME};
`
  );
  if (await hasBin('update-desktop-database')) {
    await execAsync(`update-desktop-database "${appsDir}"`).catch(() => {});
  }
  if (await hasBin('xdg-settings')) {
    await execAsync(`xdg-settings set default-url-scheme-handler ${SCHEME} ${APP_NAME.toLowerCase()}.desktop`).catch(() => {});
  }

  step(3, 3, '启用并启动服务');
  if (await hasBin('systemctl')) {
    await execAsync('systemctl --user daemon-reload').catch(() => {});
    const r = await execAsync(`systemctl --user enable --now ${APP_NAME.toLowerCase()}.service`).catch((e) => e);
    if (r instanceof Error) {
      console.log(`    ⚠️ systemctl 未能启用（无 systemd 环境时正常）：${r.message}`);
      console.log(`       手动启动：node ${target}`);
    }
  } else {
    console.log('    未检测到 systemd，请自行把下面这行加到桌面环境的「开机自启」里：');
    console.log(`      ${process.execPath} ${target}`);
  }
}

async function linuxUninstall() {
  if (await hasBin('systemctl')) {
    await execAsync(`systemctl --user disable --now ${APP_NAME.toLowerCase()}.service`).catch(() => {});
  }
  for (const p of [linuxUnitPath(), path.join(os.homedir(), '.local', 'share', 'applications', `${APP_NAME.toLowerCase()}.desktop`)]) {
    if (fs.existsSync(p)) fs.rmSync(p, { force: true });
  }
}

// ── 统一入口 ────────────────────────────────────────────────

async function cmdInstall() {
  const dir = installDir();
  const target = agentPath();

  console.log('\n壁纸一键换 · 本地代理安装\n' + '─'.repeat(52));

  // 拷到固定位置，避免原文件被挪走后开机自启失效
  let src = fs.realpathSync(process.argv[1]);
  if (src !== path.resolve(target)) {
    step(0, 3, `复制 agent 到 ${dir}`);
    ensureDir(dir);
    fs.copyFileSync(src, target);
  }

  if (process.platform === 'darwin') await macInstall(target);
  else if (process.platform === 'win32') await winInstall(target);
  else if (process.platform === 'linux') await linuxInstall(target);
  else throw new Error(`不支持自动安装的系统：${process.platform}`);

  console.log('─'.repeat(52));
  console.log('  ✅ 安装完成。现在起这台电脑：');
  console.log('     · 开机/登录后代理自动常驻，网页按钮不再是灰的');
  console.log(`     · 万一进程挂了，页面上的 wallpaper:// 会把它重新拉起来`);
  console.log(`     · 日志：${logPath()}`);
  console.log('');
  console.log('  卸载：node wallpaper-agent.js --uninstall\n');
}

async function cmdUninstall() {
  console.log('\n卸载壁纸代理…');
  if (process.platform === 'darwin') await macUninstall();
  else if (process.platform === 'win32') await winUninstall();
  else if (process.platform === 'linux') await linuxUninstall();
  console.log('  ✅ 已卸载自启与协议注册');
  if (fs.existsSync(installDir())) {
    fs.rmSync(installDir(), { recursive: true, force: true });
    console.log(`  ✅ 已删除 ${installDir()}`);
  }
  console.log('');
}

/**
 * 保证常驻服务在跑。
 * 协议唤起时用：进程可能早就被关了，这里负责把它拉起来。
 */
async function ensureServerRunning() {
  const probe = async () => {
    const ctl = new AbortController();
    const t = setTimeout(() => ctl.abort(), 1200);
    try {
      const r = await fetch(`http://${HOST}:${PORT}/health`, { signal: ctl.signal });
      clearTimeout(t);
      return r.ok;
    } catch {
      clearTimeout(t);
      return false;
    }
  };

  if (await probe()) return true;

  // 优先用安装位置那份；还没安装过就退化到当前正在跑的这份，
  // 保证 --handle-url 从源码目录直接执行时也能自举
  let target = agentPath();
  try {
    if (!fs.existsSync(target)) target = fs.realpathSync(process.argv[1]);
  } catch {
    target = process.argv[1];
  }
  ensureDir(path.dirname(target));

  // 拉起一个新实例：detached + unref，父进程退出后它继续存活
  const child = require('node:child_process').spawn(process.execPath, [target], {
    detached: true,
    stdio: 'ignore',
    env: process.env,
    cwd: path.dirname(target),
  });
  child.unref();

  // 轮询等它起来，最多 6 秒
  for (let i = 0; i < 20; i++) {
    await new Promise((r) => setTimeout(r, 300));
    if (await probe()) return true;
  }
  return false;
}

/** 被系统以 wallpaper:// 唤起时执行 */
async function cmdHandleUrl(raw) {
  // 先把请求丢给常驻服务；起不来就自己干一次
  let url;
  try {
    url = new URL(raw);
  } catch {
    console.error(`无法识别的 URL：${raw}`);
    process.exit(1);
  }
  const action = url.hostname || url.pathname.replace(/^\/+/, '');
  const target = url.searchParams.get('url');

  if (action === 'set' && target) {
    const alive = await ensureServerRunning();
    if (alive) {
      try {
        const r = await fetch(`http://${HOST}:${PORT}/set`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ url: target }),
        });
        const d = await r.json();
        console.log(d.ok ? `✅ 已设置：${target}` : `❌ 失败：${d.error || '未知错误'}`);
        process.exit(d.ok ? 0 : 1);
      } catch (e) {
        console.error('转发给常驻服务失败：', e.message);
      }
    }
    // 服务没起来 → 本进程自己把活干了
    ensureStoreDir();
    const file = await downloadToTemp(target);
    const r = await setWallpaper(file);
    const rotated = rotateOldWallpapers();
    if (r.ok) console.log(`✅ 已设为桌面壁纸（${r.method}）`);
    else console.error(`❌ ${r.error}`);
    process.exit(r.ok ? 0 : 1);
  }

  // 没有动作（只是 wallpaper://ping 探活）→ 确保服务在跑即可
  await ensureServerRunning();
  console.log('壁纸代理已在运行');
  process.exit(0);
}

function printUsage() {
  console.log(`
壁纸一键换 · 本地代理

用法：
  node wallpaper-agent.js                 启动常驻服务（默认 127.0.0.1:5899）
  node wallpaper-agent.js --install       安装：拷到固定目录 + 开机自启 + 注册 wallpaper://
  node wallpaper-agent.js --uninstall     卸载自启与协议，删掉安装目录
  node wallpaper-agent.js --status        查看安装与服务状态
  node wallpaper-agent.js --help          显示本帮助

环境变量：
  WALLPAPER_AGENT_PORT=5899       端口
  WALLPAPER_AGENT_ORIGIN=*        CORS 允许的来源（建议写死你的页面地址）
  WALLPAPER_AGENT_TOKEN=xxx       调用口令（设置后请求需带 x-wallpaper-token 头）
`);
}

async function cmdStatus() {
  const installed = fs.existsSync(agentPath());
  console.log('\n壁纸代理状态');
  console.log('─'.repeat(52));
  console.log(`  平台        ${process.platform}`);
  console.log(`  安装目录    ${installDir()}`);
  console.log(`  已安装      ${installed ? '是' : '否（运行 --install）'}`);
  if (process.platform === 'darwin') {
    console.log(`  LaunchAgent ${fs.existsSync(macPlistPath()) ? '已注册' : '未注册'}`);
    console.log(`  协议 App    ${fs.existsSync(macAppBundlePath()) ? '已创建' : '未创建'}`);
  } else if (process.platform === 'linux') {
    console.log(`  Unit        ${fs.existsSync(linuxUnitPath()) ? '已注册' : '未注册'}`);
  }
  const ctl = new AbortController();
  const t = setTimeout(() => ctl.abort(), 1500);
  let online = false;
  try {
    const r = await fetch(`http://${HOST}:${PORT}/health`, { signal: ctl.signal });
    online = r.ok;
  } catch { /* 离线 */ }
  clearTimeout(t);
  console.log(`  服务在线    ${online ? `是（http://${HOST}:${PORT}）` : '否'}`);
  console.log('');
}

// ────────────────────────────────────────────────────────────
// HTTP 服务
// ────────────────────────────────────────────────────────────

function corsHeaders(req) {
  const origin = req.headers.origin;
  let allow = ALLOW_ORIGIN;
  // 白名单模式下，命中才回显具体 Origin（配合 credentials 时需精确回显）
  if (ALLOW_ORIGIN !== '*' && origin === ALLOW_ORIGIN) allow = origin;
  return {
    'Access-Control-Allow-Origin': allow,
    'Access-Control-Allow-Methods': 'GET, POST, OPTIONS',
    'Access-Control-Allow-Headers': 'Content-Type, x-wallpaper-token',
    'Access-Control-Max-Age': '86400',
    Vary: 'Origin',
  };
}

function sendJSON(res, req, status, obj) {
  const body = JSON.stringify(obj, null, 2);
  res.writeHead(status, {
    ...corsHeaders(req),
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': Buffer.byteLength(body),
    'Cache-Control': 'no-store',
  });
  res.end(body);
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    let data = '';
    req.on('data', (chunk) => {
      data += chunk;
      if (data.length > MAX_BODY) {
        reject(new Error('请求体过大'));
        req.destroy();
      }
    });
    req.on('end', () => resolve(data));
    req.on('error', reject);
  });
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, `http://${req.headers.host || `${HOST}:${PORT}`}`);
  const route = url.pathname.replace(/\/+$/, '') || '/';

  // 双重保险：理论上绑了回环就不会有外部连接，这里再拦一层
  const remote = req.socket.remoteAddress || '';
  if (remote !== '127.0.0.1' && remote !== '::1' && remote !== '::ffff:127.0.0.1') {
    return sendJSON(res, req, 403, { ok: false, error: '本代理只接受本机请求' });
  }

  // 预检请求
  if (req.method === 'OPTIONS') {
    res.writeHead(204, corsHeaders(req));
    return res.end();
  }

  // 口令校验（可选）
  if (TOKEN) {
    const provided = req.headers['x-wallpaper-token'] || '';
    if (provided !== TOKEN) {
      return sendJSON(res, req, 401, { ok: false, error: '口令不正确，请检查 x-wallpaper-token 请求头' });
    }
  }

  try {
    // 健康检查：网页用它判断代理是否在线
    if (route === '/health') {
      return sendJSON(res, req, 200, {
        ok: true,
        service: 'wallpaper-agent',
        version: '1.0.0',
        platform: process.platform,
        arch: process.arch,
        hostname: os.hostname(),
        node: process.version,
        storeDir: ensureStoreDir(),
        supported: ['darwin', 'win32', 'linux'].includes(process.platform),
      });
    }

    // 查询当前壁纸
    if (route === '/current') {
      const cur = await getCurrentWallpaper();
      return sendJSON(res, req, 200, {
        ok: true,
        current: cur,
        note: cur === null ? '当前平台暂不支持读取壁纸路径（仅 macOS 支持）' : undefined,
      });
    }

    // 设置壁纸：支持 POST /set {url} 与 GET /set?url=... 两种调用方式
    if (route === '/set') {
      if (req.method !== 'POST' && req.method !== 'GET') {
        return sendJSON(res, req, 405, { ok: false, error: '请使用 POST 或 GET' });
      }

      let target = url.searchParams.get('url') || '';
      if (req.method === 'POST') {
        const raw = await readBody(req);
        if (raw) {
          try {
            const parsed = JSON.parse(raw);
            target = parsed.url || target;
          } catch {
            // 不是 JSON 就当成 x-www-form-urlencoded 处理
            const params = new URLSearchParams(raw);
            target = params.get('url') || target;
          }
        }
      }

      target = String(target || '').trim();
      if (!target) {
        return sendJSON(res, req, 400, { ok: false, error: '缺少 url 参数' });
      }
      if (!/^https?:\/\//i.test(target)) {
        return sendJSON(res, req, 400, { ok: false, error: 'url 必须是 http/https 地址' });
      }

      let file;
      try {
        file = await downloadToTemp(target);
      } catch (e) {
        return sendJSON(res, req, 502, {
          ok: false,
          error: `图片下载失败：${e.message}`,
          hint: '确认该 URL 在本机能访问到，图片服务是否在线',
        });
      }

      const size = fs.statSync(file).size;
      const result = await setWallpaper(file);

      if (!result.ok) {
        return sendJSON(res, req, 500, {
          ok: false,
          error: result.error,
          file,
        });
      }

      return sendJSON(res, req, 200, {
        ok: true,
        method: result.method,
        source: target,
        file,
        bytes: size,
        current: result.current || null,
      });
    }

    // 根路径：给一个极简状态页，方便用浏览器确认代理活着
    if (route === '/' && req.method === 'GET') {
      const html = `<!doctype html><meta charset="utf-8"><title>壁纸代理运行中</title>
<div style="font:14px/1.7 -apple-system,BlinkMacSystemFont,'PingFang SC',sans-serif;max-width:640px;margin:80px auto;padding:0 24px;color:#2C2C2A">
<h1 style="font-size:20px;font-weight:500">壁纸代理运行中</h1>
<p>本机代理已就绪，平台 <code>${process.platform}</code>，Node ${process.version}。</p>
<p>请在你的壁纸页（index.html）里点击「设为桌面壁纸」按钮使用它。</p>
<hr style="border:0;border-top:1px solid #e5e5e5;margin:24px 0">
<p style="color:#888780;font-size:13px">可用接口：<code>/health</code> · <code>/set?url=</code> · <code>/current</code></p>
</div>`;
      res.writeHead(200, {
        ...corsHeaders(req),
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': 'no-store',
      });
      return res.end(html);
    }

    return sendJSON(res, req, 404, { ok: false, error: `未知路由：${route}` });
  } catch (e) {
    return sendJSON(res, req, 500, { ok: false, error: `代理内部错误：${e.message}` });
  }
});

// ────────────────────────────────────────────────────────────
// 启动：CLI 子命令优先，否则起来常驻服务
// ────────────────────────────────────────────────────────────
const ARG_CMDS = new Set(['--install', '--uninstall', '--status', '--handle-url', '--help', '-h']);

(async () => {
  const argv = process.argv.slice(2);
  // 先找协议 URL，再找 CLI 子命令 —— 两者可能同时出现
  // （安装时注册的唤起命令就是 `node agent.js --handle-url "wallpaper://..."`）
  const urlArg = argv.find((a) => a.startsWith(`${SCHEME}://`));
  const cmd = argv.find((a) => ARG_CMDS.has(a));

  try {
    // 带 wallpaper:// URL 一律当作被系统唤起，优先级最高。
    // 这里必须先把 URL 摘出来单独判断：否则 --handle-url 会被识别成 cmd，
    // 而 switch 里没有它的分支，就会一路漏到下面的 server.listen()，
    // 结果协议唤起变成了「前台常驻服务」，进程不退出、把调用方吊死。
    if (urlArg) return await cmdHandleUrl(urlArg);

    switch (cmd) {
      case '--install':
        return await cmdInstall();
      case '--uninstall':
        return await cmdUninstall();
      case '--status':
        return await cmdStatus();
      case '--help':
      case '-h':
        return printUsage();
      default:
        break;
    }
  } catch (e) {
    console.error('\n❌ 操作失败：', e.message);
    process.exit(1);
  }

  // 走到这里说明是普通启动
  if (!isInstalledInPlace()) {
    console.log(`\n💡 想让它开机自启、再也不用手动开吗？执行：node ${process.argv[1]} --install\n`);
  }
  server.listen(PORT, HOST, () => {
    ensureStoreDir();
    const line = '─'.repeat(52);
    console.log(line);
    console.log('  壁纸一键换 · 本地代理已启动');
    console.log(line);
    console.log(`  监听地址   http://${HOST}:${PORT}`);
    console.log(`  当前平台   ${process.platform} (${process.arch})`);
    console.log(`  壁纸存放   ${STORE_DIR}`);
    console.log(`  CORS 源    ${ALLOW_ORIGIN}${ALLOW_ORIGIN === '*' ? '  ⚠️ 对所有网页开放' : ''}`);
    console.log(`  口令保护   ${TOKEN ? '已启用' : '未启用'}`);
    console.log(line);
    console.log('  接口一览：');
    console.log('    GET  /health          健康状态');
    console.log('    GET  /current         读取当前壁纸（仅 macOS）');
    console.log('    POST /set  {url}      下载并设为桌面壁纸');
    console.log('    GET  /set?url=...     同上（方便直接敲地址调试）');
    console.log(line);
    console.log('  Ctrl+C 停止\n');
  });
})();

server.on('error', (err) => {
  if (err.code === 'EADDRINUSE') {
    console.error(`\n端口 ${PORT} 已被占用。`);
    console.error(`换一个端口再启动：WALLPAPER_AGENT_PORT=5900 node wallpaper-agent.js`);
    console.error(`或先看看是谁占了：lsof -nP -iTCP:${PORT} -sTCP:LISTEN\n`);
  } else {
    console.error('代理启动失败：', err.message);
  }
  process.exit(1);
});

process.on('SIGINT', () => {
  console.log('\n代理已停止');
  process.exit(0);
});
