#!/usr/bin/env bash
# 交叉编译三大平台的零依赖二进制
# 产物输出到 dist/，供服务器分发下载
set -euo pipefail

cd "$(dirname "$0")"
export PATH=/opt/homebrew/bin:$PATH
export CGO_ENABLED=0

DIST=dist
rm -rf "$DIST"
mkdir -p "$DIST"

LDFLAGS="-s -w"   # 去掉符号表与调试信息，体积直接砍掉 ~35%

build() {
  local goos=$1 goarch=$2 out=$3
  printf '  %-22s ' "$out"
  GOOS=$goos GOARCH=$goarch go build -trimpath -ldflags="$LDFLAGS" -o "$DIST/$out" .
  local size
  size=$(du -h "$DIST/$out" | cut -f1)
  echo "✅ ${size}"
}

echo "交叉编译壁纸代理（Go 单文件，零依赖）"
echo "────────────────────────────────────────"

build darwin  arm64   wallpaper-agent-darwin-arm64
build darwin  amd64   wallpaper-agent-darwin-amd64
build windows amd64   wallpaper-agent-windows-amd64.exe
build linux   amd64   wallpaper-agent-linux-amd64
build linux   arm64   wallpaper-agent-linux-arm64

# macOS / Linux 必须打包成 zip。
# 原因：浏览器下载的文件没有执行权限（权限位丢失），用户双击会直接失败。
# 而 zip 会保留 Unix 权限位，解压出来的文件仍是 755，双击即可运行。
# Windows 的 exe 不依赖权限位，直接分发 exe 反而少一步解压。
echo ""
echo "打包 zip（保住执行权限，让「双击即可」成立）"
echo "────────────────────────────────────────"
cd "$DIST"
for f in wallpaper-agent-darwin-arm64 wallpaper-agent-darwin-amd64 \
         wallpaper-agent-linux-amd64 wallpaper-agent-linux-arm64; do
  if [ -f "$f" ]; then
    printf '  %-34s ' "$f.zip"
    rm -f "$f.zip"
    zip -q -X "$f.zip" "$f" && echo "✅"
  fi
done
cd ..

# 生成校验和，方便用户核对下载是否完整
cd "$DIST"
shasum -a 256 wallpaper-agent-* > SHA256SUMS.txt 2>/dev/null || true

echo "────────────────────────────────────────"
ls -lh . | tail -n +2 | awk '{printf "  %-38s %s\n", $9, $5}'
echo ""
echo "产物目录: $(pwd)"
