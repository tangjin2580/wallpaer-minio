#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
自动检测站点对外访问协议/域名，并扫描、修正项目里写死的旧地址。

用法：
  ./tools/detect-scheme.sh                 # 只检测，列出候选入口与规范 base
  ./tools/detect-scheme.sh --scan          # 检测 + 扫描写死的旧地址
  ./tools/detect-scheme.sh --fix           # 检测 + 扫描 + 自动替换（先备份）
  ./tools/detect-scheme.sh --domain xx.com --port 9999

设计要点：
  - 服务端生成「给浏览器用的绝对 URL」时，不能写死 http + 端口；本脚本探测出
    真正可用的入口后，把项目里写死的旧地址换成规范 base。
  - --fix 只改本地文件、自动备份到 backup/auto-fix-<时间>/，不碰服务器。
    要上线请自行 scp + docker cp + nginx -s reload。
  - 内网/回环地址（127.0.0.1、192.168.x、10.x、172.16-31.x）一律不动，
    它们是本地代理 / MinIO 的内部地址，跟对外协议无关。
  - 只扫描「主域同后缀」的地址（如 tangjn.cn / tangjn.xyz），避免误伤第三方链接。
"""
import argparse
import re
import shutil
import sys
import urllib.request
from datetime import datetime
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SKIP_DIRS = {'.git', 'backup', 'dist', 'node_modules', '.workbuddy'}
EXTS = {'.php', '.html', '.htm', '.js', '.go', '.sh', '.md'}
# 站点特征：命中任一即认为该入口是本站
SITE_MARKERS = re.compile(r'随机壁纸|图荒了|/random\.php|wallpaper-agent|"source"\s*:', re.I)


def probe(url: str, timeout: int) -> bool:
    """探测一个 URL 是否是本站：HTTP 200 且响应体含站点特征。"""
    try:
        req = urllib.request.Request(url, headers={'User-Agent': 'Mozilla/5.0'})
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            if resp.status != 200:
                return False
            # 限制读取量，首页约 130KB，取前 512KB 足够
            body = resp.read(512 * 1024).decode('utf-8', 'ignore')
            return bool(SITE_MARKERS.search(body))
    except Exception:
        return False


def detect(domain: str, port: int, timeout: int):
    """按优先级探测入口，返回规范 base（无末尾斜杠）。"""
    urls = [
        f'https://{domain}/',
        f'http://{domain}/',
        f'https://{domain}:{port}/',
        f'http://{domain}:{port}/',
    ]
    print('== 探测入口状态：')
    results = {}
    for u in urls:
        ok = probe(u, timeout)
        results[u] = ok
        print(f'  {u:44} {"可用" if ok else "不可用"}')

    # 优先级：443 反代 > 80 > 直出端口
    priority = [f'https://{domain}', f'http://{domain}', f'http://{domain}:{port}']
    canon = next((b for b in priority if results.get(b + '/', False)), None)
    if canon is None:
        print('错误：候选入口都不可用，请检查 --domain / --port 或服务状态。', file=sys.stderr)
        sys.exit(1)
    print()
    print(f'规范对外 base  = {canon}')
    print('（服务端生成图片链接/下载链接应以它为准，不要写死 http+端口）')
    return canon


def main_domain(domain: str) -> str:
    """从 tangjn.cn 提取主域 tangjn，用于匹配同主域的其他后缀。"""
    parts = domain.split('.')
    return parts[-2] if len(parts) >= 2 else domain


def scan(canon: str, domain: str):
    """扫描项目里写死的对外地址，返回 [(path, lineno, old, line), ...]。"""
    main = main_domain(domain)
    # 匹配 http(s)://<主域>.<后缀>[:端口]，如 tangjn.cn / tangjn.xyz:9999
    pat = re.compile(r'https?://' + re.escape(main) + r'\.[A-Za-z]+(?::\d+)?')
    hits = []
    for p in sorted(ROOT.rglob('*')):
        if not p.is_file() or p.suffix.lower() not in EXTS:
            continue
        if any(part in SKIP_DIRS for part in p.relative_to(ROOT).parts):
            continue
        try:
            text = p.read_text(encoding='utf-8')
        except (UnicodeDecodeError, OSError):
            continue
        for lineno, line in enumerate(text.splitlines(), 1):
            for m in pat.finditer(line):
                old = m.group(0)
                # 已经等于规范 base 的跳过（避免无意义改动）
                if old != canon:
                    hits.append((p, lineno, old, line.strip()))
    return hits


def do_fix(hits, canon: str):
    """按文件聚合后替换，备份原文件到 backup/auto-fix-<时间>/。"""
    stamp = datetime.now().strftime('%Y%m%d-%H%M%S')
    backup = ROOT / 'backup' / f'auto-fix-{stamp}'
    per_file = {}
    for path, _lineno, old, _line in hits:
        per_file.setdefault(path, set()).add(old)

    for path, olds in per_file.items():
        text = path.read_text(encoding='utf-8')
        count = 0
        for old in olds:
            count += text.count(old)
            text = text.replace(old, canon)
        rel = path.relative_to(ROOT)
        target = backup / rel
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(path, target)
        path.write_text(text, encoding='utf-8')
        print(f'  {rel}: 替换 {count} 处')

    print()
    print(f'完成。备份在 backup/auto-fix-{stamp}/')
    print('上线请自行：scp 到服务器 -> docker cp 进容器 -> chown nginx:nginx -> nginx -s reload')


def main():
    ap = argparse.ArgumentParser(description='检测站点对外协议并修正写死的地址')
    ap.add_argument('--scan', action='store_true', help='检测 + 扫描写死地址')
    ap.add_argument('--fix', action='store_true', help='检测 + 扫描 + 自动替换（先备份）')
    ap.add_argument('--domain', default='tangjn.cn', help='对外域名，默认 tangjn.cn')
    ap.add_argument('--port', type=int, default=9999, help='容器直出端口，默认 9999')
    ap.add_argument('--timeout', type=int, default=8, help='探测超时秒数，默认 8')
    args = ap.parse_args()

    canon = detect(args.domain, args.port, args.timeout)
    if not (args.scan or args.fix):
        return

    print()
    print('== 扫描项目里写死的对外地址（排除内网 / 备份 / vendor）...')
    hits = scan(canon, args.domain)
    if not hits:
        print('  未发现写死的对外地址。')
        return
    print(f'  发现 {len(hits)} 处：')
    for path, lineno, old, line in hits:
        print(f'  {path.relative_to(ROOT)}:{lineno}  [{old}]  {line[:90]}')

    if not args.fix:
        print()
        print('（加 --fix 才会替换；当前只扫描）')
        return

    print()
    print(f'== 替换为 {canon}')
    do_fix(hits, canon)


if __name__ == '__main__':
    main()
