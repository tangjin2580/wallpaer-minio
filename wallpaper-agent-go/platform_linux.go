//go:build linux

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

func platformName() string { return "Linux" }

func detachedAttr() *syscall.SysProcAttr {
	return &syscall.SysProcAttr{Setpgid: true}
}

func installDir() string {
	base := os.Getenv("XDG_DATA_HOME")
	if base == "" {
		home, _ := os.UserHomeDir()
		base = filepath.Join(home, ".local", "share")
	}
	return filepath.Join(base, strings.ToLower(appName))
}

func installedExePath() string {
	return filepath.Join(installDir(), "wallpaper-agent")
}

func runTimeout(d time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), d)
	defer cancel()
	out, err := exec.CommandContext(ctx, name, args...).CombinedOutput()
	return string(out), err
}

func currentWallpaper() string { return "" }

// processRunning 判断某个进程名是否在跑（直接读 /proc，不依赖外部命令）
func processRunning(name string) bool {
	entries, err := os.ReadDir("/proc")
	if err != nil {
		return false
	}
	for _, e := range entries {
		n := e.Name()
		if len(n) == 0 || n[0] < '0' || n[0] > '9' {
			continue
		}
		b, err := os.ReadFile(filepath.Join("/proc", n, "comm"))
		if err != nil {
			continue
		}
		if strings.TrimSpace(string(b)) == name {
			return true
		}
	}
	return false
}

// detectDesktopEnv 返回桌面环境标识（小写）。
//
// 不能只看 XDG_CURRENT_DESKTOP：systemd user service、SSH 会话里这个变量
// 经常是空的，所以再兜一层进程探测。
func detectDesktopEnv() string {
	for _, k := range []string{"XDG_CURRENT_DESKTOP", "XDG_SESSION_DESKTOP", "DESKTOP_SESSION"} {
		if v := strings.ToLower(strings.TrimSpace(os.Getenv(k))); v != "" {
			return v
		}
	}
	// 环境变量全空 → 看桌面的主进程是谁在跑
	for _, p := range []struct{ bin, name string }{
		{"cinnamon", "cinnamon"},
		{"gnome-shell", "gnome"},
		{"plasmashell", "kde"},
		{"xfce4-session", "xfce"},
		{"mate-panel", "mate"},
		{"marco", "mate"},
		{"lxsession", "lxde"},
	} {
		if processRunning(p.bin) {
			return p.name
		}
	}
	return ""
}

// desktopSupported 判断当前桌面环境是否有对应的换壁纸手段
func desktopSupported(de string) bool {
	switch {
	case isGnomeLike(de), strings.Contains(de, "cinnamon"), strings.Contains(de, "mate"),
		strings.Contains(de, "xfce"), strings.Contains(de, "kde"),
		strings.Contains(de, "plasma"):
		return hasBin("gsettings")
	case hasBin("feh"):
		return true
	}
	return false
}

func isGnomeLike(de string) bool {
	for _, k := range []string{"gnome", "unity", "pantheon", "pop", "cosmic", "budgie"} {
		if strings.Contains(de, k) {
			return true
		}
	}
	return false
}

func probeWallpaperSupport() error {
	if os.Getenv("DISPLAY") == "" && os.Getenv("WAYLAND_DISPLAY") == "" {
		return fmt.Errorf("未检测到图形会话（DISPLAY/WAYLAND_DISPLAY 为空），换壁纸必须在已登录桌面环境里运行")
	}
	de := detectDesktopEnv()
	if de == "" {
		return fmt.Errorf("无法识别桌面环境，且未安装 feh 兜底（sudo apt install feh）")
	}
	if !desktopSupported(de) {
		return fmt.Errorf("暂不支持的桌面环境：%s。可安装 feh 兜底：sudo apt install feh", de)
	}
	return nil
}

// ── 换壁纸：按桌面环境分发 ────────────────────────────────

func setWallpaper(file string) (string, error) {
	if err := probeWallpaperSupport(); err != nil {
		return "", err
	}
	de := detectDesktopEnv()
	uri := "file://" + file

	switch {
	// Cinnamon（Linux Mint 默认桌面）有自己独立的 schema，
	// 用 org.gnome.desktop.background 是不生效的 —— 很容易踩空。
	case strings.Contains(de, "cinnamon") && hasBin("gsettings"):
		if _, err := runTimeout(15*time.Second, "gsettings", "set",
			"org.cinnamon.desktop.background", "picture-uri", uri); err != nil {
			return "", fmt.Errorf("gsettings（Cinnamon）失败：%v", err)
		}
		// 下面两项是非关键项：老版本 Cinnamon 没有 picture-uri-dark，失败也无所谓
		runTimeout(10*time.Second, "gsettings", "set",
			"org.cinnamon.desktop.background", "picture-uri-dark", uri)
		runTimeout(10*time.Second, "gsettings", "set",
			"org.cinnamon.desktop.background", "picture-options", "zoom")
		return "gsettings（Cinnamon）", nil

	case isGnomeLike(de) && hasBin("gsettings"):
		if _, err := runTimeout(15*time.Second, "gsettings", "set",
			"org.gnome.desktop.background", "picture-uri", uri); err != nil {
			return "", fmt.Errorf("gsettings 设置失败：%v", err)
		}
		runTimeout(10*time.Second, "gsettings", "set",
			"org.gnome.desktop.background", "picture-uri-dark", uri)
		runTimeout(10*time.Second, "gsettings", "set",
			"org.gnome.desktop.background", "picture-options", "zoom")
		return "gsettings（GNOME 系）", nil

	case (strings.Contains(de, "kde") || strings.Contains(de, "plasma")) &&
		hasBin("plasma-apply-wallpaperimage"):
		if _, err := runTimeout(20*time.Second, "plasma-apply-wallpaperimage", file); err != nil {
			return "", fmt.Errorf("plasma-apply-wallpaperimage 失败：%v", err)
		}
		return "plasma-apply-wallpaperimage（KDE）", nil

	case strings.Contains(de, "xfce") && hasBin("xfconf-query"):
		out, err := runTimeout(15*time.Second, "sh", "-c",
			"xfconf-query -c xfce4-desktop -l | grep -E 'last-image$|image-path$'")
		if err != nil || strings.TrimSpace(out) == "" {
			return "", fmt.Errorf("XFCE 下未找到壁纸属性")
		}
		for _, p := range strings.Fields(out) {
			runTimeout(10*time.Second, "xfconf-query", "-c", "xfce4-desktop", "-p", p, "-s", file)
		}
		return "xfconf-query（XFCE）", nil

	case strings.Contains(de, "mate") && hasBin("gsettings"):
		if _, err := runTimeout(15*time.Second, "gsettings", "set",
			"org.mate.background", "picture-filename", file); err != nil {
			return "", fmt.Errorf("gsettings（MATE）失败：%v", err)
		}
		return "gsettings（MATE）", nil

	case hasBin("feh"):
		if _, err := runTimeout(15*time.Second, "feh", "--bg-scale", file); err != nil {
			return "", fmt.Errorf("feh 失败：%v", err)
		}
		return "feh（通用 X11）", nil
	}

	if de == "" {
		de = "（未能识别）"
	}
	return "", fmt.Errorf("未能识别的 Linux 桌面环境：%s。请安装 feh（sudo apt install feh）作为兜底", de)
}

// ── 安装：systemd user unit + x-scheme-handler ─────────────

func linuxUnitPath() string {
	home, _ := os.UserHomeDir()
	return filepath.Join(home, ".config", "systemd", "user", strings.ToLower(appName)+".service")
}

func linuxDesktopPath() string {
	home, _ := os.UserHomeDir()
	return filepath.Join(home, ".local", "share", "applications", strings.ToLower(appName)+".desktop")
}

func platformInstall(target string) error {
	step(2, 4, "写入 systemd user unit")
	unitPath := linuxUnitPath()
	if err := os.MkdirAll(filepath.Dir(unitPath), 0o755); err != nil {
		return err
	}
	env := ""
	if v := os.Getenv("WALLPAPER_AGENT_ORIGIN"); v != "" {
		env += fmt.Sprintf("Environment=WALLPAPER_AGENT_ORIGIN=%s\n", v)
	}
	if v := os.Getenv("WALLPAPER_AGENT_TOKEN"); v != "" {
		env += fmt.Sprintf("Environment=WALLPAPER_AGENT_TOKEN=%s\n", v)
	}
	// 图形会话变量：有的发行版 systemd --user 不会自动导入它们，
	// 缺 DISPLAY 就直接换不了壁纸。安装时顺手固化下来（读不到就不写）。
	for _, k := range []string{"DISPLAY", "WAYLAND_DISPLAY"} {
		if v := os.Getenv(k); v != "" {
			env += fmt.Sprintf("Environment=%s=%s\n", k, v)
		}
	}
	if de := detectDesktopEnv(); de != "" {
		env += fmt.Sprintf("Environment=XDG_CURRENT_DESKTOP=%s\n", de)
	}
	unit := fmt.Sprintf(`[Unit]
Description=Wallpaper Agent (网页一键换桌面壁纸)
After=graphical-session.target

[Service]
Type=simple
ExecStart=%s --serve
Restart=always
RestartSec=3
%s
[Install]
WantedBy=default.target
`, target, env)
	if err := os.WriteFile(unitPath, []byte(unit), 0o644); err != nil {
		return err
	}
	fmt.Printf("         %s\n", unitPath)

	step(3, 4, "注册 wallpaper:// 协议")
	desktop := fmt.Sprintf(`[Desktop Entry]
Type=Application
Name=WallpaperAgent
Exec=%s --handle-url %%u
NoDisplay=true
MimeType=x-scheme-handler/%s;
`, target, scheme)
	dp := linuxDesktopPath()
	os.MkdirAll(filepath.Dir(dp), 0o755)
	if err := os.WriteFile(dp, []byte(desktop), 0o644); err != nil {
		return err
	}
	runTimeout(15*time.Second, "xdg-mime", "default",
		strings.ToLower(appName)+".desktop", "x-scheme-handler/"+scheme)

	step(4, 4, "启动服务")
	if out, err := runTimeout(20*time.Second, "systemctl", "--user", "daemon-reload"); err != nil {
		fmt.Printf("    ⚠️ daemon-reload 失败：%v %s\n", err, out)
	}
	if out, err := runTimeout(20*time.Second, "systemctl", "--user", "enable", "--now",
		strings.ToLower(appName)+".service"); err != nil {
		fmt.Printf("    ⚠️ 启动失败（可手动跑 %s）：%v %s\n", target, err, out)
	}
	return nil
}

// stopService 停掉正在运行的实例（更新二进制前调用，避免文件被占用）。
// 只停不删，随后的 platformInstall 会重新 enable + start。
func stopService() {
	// SSH 里执行时 XDG_RUNTIME_DIR 可能没设，补一下再找 user bus
	if os.Getenv("XDG_RUNTIME_DIR") == "" {
		os.Setenv("XDG_RUNTIME_DIR", fmt.Sprintf("/run/user/%d", os.Getuid()))
	}
	runTimeout(15*time.Second, "systemctl", "--user", "stop", strings.ToLower(appName)+".service")
	runTimeout(10*time.Second, "pkill", "-x", "wallpaper-agent")
}

func platformUninstall() error {
	name := strings.ToLower(appName) + ".service"
	runTimeout(15*time.Second, "systemctl", "--user", "stop", name)
	runTimeout(15*time.Second, "systemctl", "--user", "disable", name)
	// stop 之后仍可能有残留进程占着端口
	runTimeout(10*time.Second, "pkill", "-f", installedExePath())
	os.Remove(linuxUnitPath())
	os.Remove(linuxDesktopPath())
	runTimeout(10*time.Second, "systemctl", "--user", "daemon-reload")
	return nil
}

func printPlatformStatus() {
	name := strings.ToLower(appName) + ".service"
	out, err := runTimeout(5*time.Second, "systemctl", "--user", "is-enabled", name)
	if err == nil && strings.TrimSpace(out) == "enabled" {
		fmt.Printf("  开机自启   已启用（systemd --user）\n")
	} else {
		fmt.Printf("  开机自启   未启用（运行 --install 开启）\n")
	}
	if _, err := os.Stat(linuxDesktopPath()); err == nil {
		fmt.Printf("  协议注册   wallpaper:// 已注册\n")
	} else {
		fmt.Printf("  协议注册   未注册\n")
	}
}
