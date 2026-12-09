//go:build darwin

package main

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"
)

func platformName() string { return "macOS" }

func detachedAttr() *syscall.SysProcAttr {
	return &syscall.SysProcAttr{Setpgid: true}
}

func installDir() string {
	home, _ := os.UserHomeDir()
	return filepath.Join(home, "Library", "Application Support", appName)
}

func installedExePath() string {
	return filepath.Join(installDir(), "wallpaper-agent")
}

// ── 换壁纸 ────────────────────────────────────────────────
//
// 重要经验：官方推荐的 osascript → System Events 方案，在没给「辅助功能」授权时
// 不会报错，而是把 AppleEvent 挂到超时（实测硬卡 2 分钟报 -1712）。
// 所以首选「直接改 Dock 壁纸数据库 + 重启 Dock」：零授权、秒生效。

const macImgLike = "value LIKE '%.jpg' OR value LIKE '%.jpeg' OR value LIKE '%.png' OR " +
	"value LIKE '%.webp' OR value LIKE '%.gif' OR value LIKE '%.bmp' OR " +
	"value LIKE '%.heic' OR value LIKE '%.tiff'"

func macDB() string {
	home, _ := os.UserHomeDir()
	return filepath.Join(home, "Library", "Application Support", "Dock", "desktoppicture.db")
}

func toTilde(p string) string {
	home, _ := os.UserHomeDir()
	if strings.HasPrefix(p, home) {
		return "~" + p[len(home):]
	}
	return p
}

func expandTilde(p string) string {
	if strings.HasPrefix(p, "~/") {
		home, _ := os.UserHomeDir()
		return filepath.Join(home, p[2:])
	}
	return p
}

func sqlEscape(s string) string {
	return strings.ReplaceAll(s, "'", "''")
}

/** 用超时保护跑一条命令，避免 osascript 没授权时挂死 */
func runTimeout(d time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), d)
	defer cancel()
	out, err := exec.CommandContext(ctx, name, args...).CombinedOutput()
	return string(out), err
}

func currentWallpaper() string {
	db := macDB()
	if _, err := os.Stat(db); err != nil || !hasBin("sqlite3") {
		return ""
	}
	out, err := runTimeout(10*time.Second, "sqlite3", db,
		"SELECT value FROM data WHERE "+macImgLike+" LIMIT 1;")
	if err != nil {
		return ""
	}
	v := strings.TrimSpace(out)
	if v == "" {
		return ""
	}
	return expandTilde(v)
}

func probeWallpaperSupport() error {
	if _, err := os.Stat(macDB()); err != nil {
		return fmt.Errorf("未找到 Dock 壁纸数据库，可能不在桌面会话中")
	}
	if !hasBin("sqlite3") {
		return fmt.Errorf("系统缺少 sqlite3（macOS 应自带）")
	}
	return nil
}

func setWallpaper(file string) (string, error) {
	base := filepath.Base(file)
	db := macDB()

	if _, err := os.Stat(db); err == nil && hasBin("sqlite3") {
		sql := fmt.Sprintf("UPDATE data SET value = '%s' WHERE %s;", sqlEscape(toTilde(file)), macImgLike)
		if _, err := runTimeout(10*time.Second, "sqlite3", db, sql); err == nil {
			runTimeout(10*time.Second, "killall", "Dock")
			if strings.Contains(currentWallpaper(), base) {
				return "macOS 壁纸数据库（免授权，已重启 Dock）", nil
			}
		}
	}

	// 备用 1：System Events（需辅助功能授权，超时必须短）
	_, err := runTimeout(15*time.Second, "osascript", "-e",
		fmt.Sprintf(`tell application "System Events" to tell every desktop to set picture to "%s"`, file))
	if err == nil && strings.Contains(currentWallpaper(), base) {
		return "macOS System Events", nil
	}

	// 备用 2：Finder（老系统兼容）
	_, err = runTimeout(15*time.Second, "osascript", "-e",
		fmt.Sprintf(`tell application "Finder" to set desktop picture to POSIX file "%s"`, file))
	if err == nil && strings.Contains(currentWallpaper(), base) {
		return "macOS Finder", nil
	}

	return "", fmt.Errorf("macOS 换壁纸失败。请确认在已登录的桌面会话中运行；" +
		"若 ~/Library/Application Support/Dock/desktoppicture.db 被占用，可注销重登录后重试")
}

// ── 安装：LaunchAgent + 最小 .app bundle 挂协议 ────────────

func macPlistPath() string {
	home, _ := os.UserHomeDir()
	return filepath.Join(home, "Library", "LaunchAgents", "com."+strings.ToLower(appName)+".plist")
}

func macAppPath() string {
	home, _ := os.UserHomeDir()
	return filepath.Join(home, "Applications", appName+".app")
}

func macPlistContent(target string) string {
	env := ""
	if v := os.Getenv("WALLPAPER_AGENT_ORIGIN"); v != "" {
		env += fmt.Sprintf("      <key>WALLPAPER_AGENT_ORIGIN</key>\n      <string>%s</string>\n", v)
	}
	if v := os.Getenv("WALLPAPER_AGENT_TOKEN"); v != "" {
		env += fmt.Sprintf("      <key>WALLPAPER_AGENT_TOKEN</key>\n      <string>%s</string>\n", v)
	}
	envBlock := ""
	if env != "" {
		envBlock = "  <key>EnvironmentVariables</key>\n  <dict>\n" + env + "  </dict>\n"
	}
	logFile := filepath.Join(installDir(), "agent.log")
	return fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>com.%s</string>
  <key>ProgramArguments</key>
  <array>
    <string>%s</string>
    <string>--serve</string>
  </array>
%s  <key>RunAtLoad</key>
  <true/>
  <key>KeepAlive</key>
  <true/>
  <key>StandardOutPath</key>
  <string>%s</string>
  <key>StandardErrorPath</key>
  <string>%s</string>
</dict>
</plist>
`, strings.ToLower(appName), target, envBlock, logFile, logFile)
}

/** macOS 的 URL scheme 必须挂在 .app bundle 上，光有二进制注册不了 */
func macRegisterScheme(target string) (string, error) {
	app := macAppPath()
	macos := filepath.Join(app, "Contents", "MacOS")
	if err := os.MkdirAll(macos, 0o755); err != nil {
		return "", err
	}
	info := fmt.Sprintf(`<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>CFBundleName</key><string>%s</string>
  <key>CFBundleDisplayName</key><string>壁纸一键换</string>
  <key>CFBundleIdentifier</key><string>com.%s</string>
  <key>CFBundleVersion</key><string>1.0</string>
  <key>CFBundlePackageType</key><string>APPL</string>
  <key>CFBundleExecutable</key><string>%s</string>
  <key>LSUIElement</key><true/>
  <key>CFBundleURLTypes</key>
  <array>
    <dict>
      <key>CFBundleURLName</key><string>com.%s.url</string>
      <key>CFBundleURLSchemes</key>
      <array><string>%s</string></array>
    </dict>
  </array>
</dict>
</plist>
`, appName, strings.ToLower(appName), appName, strings.ToLower(appName), scheme)
	if err := os.WriteFile(filepath.Join(app, "Contents", "Info.plist"), []byte(info), 0o644); err != nil {
		return "", err
	}
	launcher := filepath.Join(macos, appName)
	script := fmt.Sprintf("#!/bin/bash\n# 被 wallpaper:// 唤起时执行，把 URL 原样交给 agent\nexec %q --handle-url \"$1\"\n", target)
	if err := os.WriteFile(launcher, []byte(script), 0o755); err != nil {
		return "", err
	}
	// 让 LaunchServices 立刻认账，否则要等到重启才生效
	runTimeout(20*time.Second,
		"/System/Library/Frameworks/CoreServices.framework/Frameworks/LaunchServices.framework/Support/lsregister",
		"-R", "-f", app)
	return app, nil
}

func platformInstall(target string) error {
	step(2, 4, "写入 LaunchAgent（登录即启动 + 崩溃自动拉起）")
	if err := os.MkdirAll(filepath.Dir(macPlistPath()), 0o755); err != nil {
		return err
	}
	if err := os.WriteFile(macPlistPath(), []byte(macPlistContent(target)), 0o644); err != nil {
		return err
	}
	fmt.Printf("         %s\n", macPlistPath())

	step(3, 4, "注册 wallpaper:// 协议")
	app, err := macRegisterScheme(target)
	if err != nil {
		return err
	}
	fmt.Printf("         %s\n", app)

	step(4, 4, "启动服务")
	out, err := runTimeout(20*time.Second, "launchctl", "load", "-w", macPlistPath())
	if err != nil && !strings.Contains(out, "already loaded") {
		fmt.Printf("    ⚠️ launchctl 加载失败：%v %s\n", err, out)
	}
	return nil
}

// stopService 停掉正在运行的实例（更新二进制前调用，避免文件被占用）。
// 只停不删，随后的 platformInstall 会把服务重新拉起来。
func stopService() {
	runTimeout(10*time.Second, "launchctl", "unload", "-w", macPlistPath())
	runTimeout(10*time.Second, "pkill", "-f", installedExePath())
}

func platformUninstall() error {
	runTimeout(10*time.Second, "launchctl", "unload", "-w", macPlistPath())
	// 卸载 plist 不会杀掉已运行的进程，必须显式清理，否则端口一直被占着
	runTimeout(10*time.Second, "pkill", "-f", installedExePath())
	os.Remove(macPlistPath())
	os.RemoveAll(macAppPath())
	return nil
}

func printPlatformStatus() {
	out, err := runTimeout(5*time.Second, "launchctl", "list")
	installed := false
	if err == nil && strings.Contains(out, "com."+strings.ToLower(appName)) {
		installed = true
	}
	if installed {
		fmt.Printf("  开机自启   已注册（launchd，KeepAlive 崩溃自愈）\n")
	} else {
		fmt.Printf("  开机自启   未注册（运行 --install 开启）\n")
	}
	if _, err := os.Stat(macAppPath()); err == nil {
		fmt.Printf("  协议注册   wallpaper:// 已注册（%s）\n", macAppPath())
	} else {
		fmt.Printf("  协议注册   未注册\n")
	}
}
