//go:build windows

package main

import (
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"unsafe"
)

func platformName() string { return "Windows" }

func detachedAttr() *syscall.SysProcAttr {
	return &syscall.SysProcAttr{CreationFlags: 0x00000008} // DETACHED_PROCESS
}

/** 隐藏窗口地跑命令，避免黑框一闪 */
func hiddenCmd(name string, args ...string) *exec.Cmd {
	cmd := exec.Command(name, args...)
	cmd.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	return cmd
}

func installDir() string {
	base := os.Getenv("LOCALAPPDATA")
	if base == "" {
		home, _ := os.UserHomeDir()
		base = filepath.Join(home, "AppData", "Local")
	}
	return filepath.Join(base, appName)
}

func installedExePath() string {
	return filepath.Join(installDir(), "wallpaper-agent.exe")
}

// ── 换壁纸：直接调 user32.dll，不依赖 PowerShell ──────────

var (
	user32                    = syscall.NewLazyDLL("user32.dll")
	procSystemParametersInfoW = user32.NewProc("SystemParametersInfoW")
)

const (
	spiSetDeskWallpaper = 0x0014
	spiGetDeskWallpaper = 0x0073
	spifUpdateIniFile   = 0x01
	spifSendChange      = 0x02
)

func setWallpaper(file string) (string, error) {
	abs, err := filepath.Abs(file)
	if err != nil {
		abs = file
	}
	p, err := syscall.UTF16PtrFromString(abs)
	if err != nil {
		return "", err
	}
	ret, _, errno := procSystemParametersInfoW.Call(
		spiSetDeskWallpaper,
		0,
		uintptr(unsafe.Pointer(p)),
		spifUpdateIniFile|spifSendChange,
	)
	if ret == 0 {
		return "", fmt.Errorf("SystemParametersInfo(SPI_SETDESKWALLPAPER) 失败：%v", errno)
	}
	return "Windows SystemParametersInfo(SPI_SETDESKWALLPAPER)", nil
}

func currentWallpaper() string {
	buf := make([]uint16, 260)
	ret, _, _ := procSystemParametersInfoW.Call(
		spiGetDeskWallpaper,
		uintptr(len(buf)),
		uintptr(unsafe.Pointer(&buf[0])),
		0,
	)
	if ret == 0 {
		return ""
	}
	return syscall.UTF16ToString(buf)
}

func probeWallpaperSupport() error {
	// Windows 下只要能加载 user32.dll 即可，桌面会话通常都在
	if err := user32.Load(); err != nil {
		return fmt.Errorf("无法加载 user32.dll：%v", err)
	}
	return nil
}

// ── 安装：注册表协议 + 计划任务登录自启 ────────────────────

func platformInstall(target string) error {
	step(2, 4, "写入 URL 协议表项 wallpaper://")
	// 协议命令里必须带 %1，系统会把完整 URL 传进来
	cmdStr := fmt.Sprintf(`"%s" --handle-url "%%1"`, target)
	cmds := [][]string{
		{"add", `HKCU\Software\Classes\` + scheme, "/ve", "/d", "URL:Wallpaper Agent Protocol", "/f"},
		{"add", `HKCU\Software\Classes\` + scheme, "/v", "URL Protocol", "/d", "", "/f"},
		{"add", `HKCU\Software\Classes\` + scheme + `\shell\open\command`, "/ve", "/d", cmdStr, "/f"},
	}
	for _, c := range cmds {
		if out, err := hiddenCmd("reg", c...).CombinedOutput(); err != nil {
			fmt.Printf("    ⚠️ 注册表写入失败：%v %s\n", err, out)
		}
	}

	step(3, 4, "注册登录自启（计划任务，隐藏窗口）")
	// 用 PowerShell 包装以隐藏控制台窗口
	tr := fmt.Sprintf(`powershell -WindowStyle Hidden -NoProfile -Command "& '%s' --serve"`, target)
	out, err := hiddenCmd("schtasks",
		"/create", "/tn", appName, "/tr", tr, "/sc", "onlogon", "/rl", "limited", "/f").CombinedOutput()
	if err != nil {
		fmt.Printf("    ⚠️ 计划任务创建失败（服务仍可手动启动）：%v %s\n", err, out)
	}

	step(4, 4, "启动任务")
	if out, err := hiddenCmd("schtasks", "/run", "/tn", appName).CombinedOutput(); err != nil {
		fmt.Printf("    （立刻启动失败，登录时会自动起来：%s）\n", strings.TrimSpace(string(out)))
	}
	return nil
}

// stopService 停掉正在运行的实例（更新二进制前调用）。
// Windows 不允许覆盖正在运行的 exe，必须先结束进程。
func stopService() {
	hiddenCmd("schtasks", "/end", "/tn", appName).CombinedOutput()
	hiddenCmd("taskkill", "/F", "/IM", "wallpaper-agent.exe").CombinedOutput()
	time.Sleep(500 * time.Millisecond) // 等文件句柄真正释放
}

func platformUninstall() error {
	hiddenCmd("schtasks", "/delete", "/tn", appName, "/f").CombinedOutput()
	hiddenCmd("reg", "delete", `HKCU\Software\Classes\`+scheme, "/f").CombinedOutput()
	// 计划任务删掉不会终止已运行的进程
	hiddenCmd("taskkill", "/F", "/IM", "wallpaper-agent.exe").CombinedOutput()
	return nil
}

func printPlatformStatus() {
	out, err := hiddenCmd("schtasks", "/query", "/tn", appName).CombinedOutput()
	if err == nil && strings.Contains(string(out), appName) {
		fmt.Printf("  开机自启   已注册（计划任务 onlogon）\n")
	} else {
		fmt.Printf("  开机自启   未注册（运行 --install 开启）\n")
	}
	if out, err := hiddenCmd("reg", "query", `HKCU\Software\Classes\`+scheme).CombinedOutput(); err == nil {
		_ = out
		fmt.Printf("  协议注册   wallpaper:// 已注册\n")
	} else {
		fmt.Printf("  协议注册   未注册\n")
	}
	_ = time.Second
}
