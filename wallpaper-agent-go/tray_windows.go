//go:build windows

package main

// Windows 系统托盘支持：让代理以「无窗口后台」常驻，在任务栏通知区挂图标。
// 纯 syscall 调 user32/shell32，不引入任何 cgo / 第三方依赖，保持单文件零依赖。
//
// 设计：
//   - HTTP 服务照常在 goroutine 里跑（startServer 保持不变）
//   - 主线程进入 Win32 消息循环 + 托盘图标
//   - 右键菜单：打开壁纸墙 / 重新唤起代理 / 退出
//   - 双击图标：打开壁纸墙
//   - 图标用 //go:embed 内嵌，运行时释放到安装目录再 LoadImage
//   - 只在 --serve（自启/常驻）模式启用托盘；手动 --install/--status 等仍是普通控制台输出

import (
	_ "embed"
	"net/http"
	"os"
	"path/filepath"
	"syscall"
	"time"
	"unsafe"
)

//go:embed assets/icon.ico
var trayIconBytes []byte

// ── Win32 常量 ──────────────────────────────────────────────
const (
	wmDestroy      = 0x0002
	wmCommand      = 0x0111
	wmAppTray      = 0x0800 // WM_APP，托盘回调消息
	wmLButtonUp    = 0x0202
	wmRButtonUp    = 0x0205
	wmLButtonDblclk = 0x0203

	nimAdd    = 0x00000000
	nimModify = 0x00000001
	nimDelete = 0x00000002

	nifMessage = 0x00000001
	nifIcon    = 0x00000002
	nifTip     = 0x00000004
	nifState   = 0x00000010

	imageIcon      = 0x0001
	lrLoadFromFile = 0x00000002
	lrShared       = 0x00000008

	mfString    = 0x00000000
	mfSeparator = 0x00000800
	mfDisabled  = 0x00000002

	tpmRightAlign  = 0x0008
	tpmReturnCmd   = 0x0100
	tpmRightButton = 0x0002 // TPM_RIGHTBUTTON，右键项也响应
	tpmNonNotify   = 0x0800 // TPM_NONNOTIFY，避免菜单关不掉

	menuOpen = 1001
	menuHot  = 1002
	menuExit = 1003

	swHide = 0

	// 壁纸墙地址（打开托盘菜单「打开壁纸墙」用），可用环境变量覆盖
	defaultGalleryURL = "http://tangjn.cn:9999/wall.php"
)

// ── 结构体（内存布局必须与 Win32 一致） ──────────────────────
type point struct {
	X int32
	Y int32
}

type notifyIconData struct {
	cbSize           uint32
	hwnd             uintptr
	uID              uint32
	uFlags           uint32
	uCallbackMessage uint32
	hIcon            uintptr
	szTip            [128]uint16
	dwState          uint32
	dwStateMask      uint32
	szInfo           [256]uint16
	uTimeout         uint32
	szInfoTitle      [64]uint16
	dwInfoFlags      uint32
	guidItem         [16]byte
	hBalloonIcon     uintptr
}

type wndClassExW struct {
	cbSize        uint32
	style         uint32
	lpfnWndProc   uintptr
	cbClsExtra    int32
	cbWndExtra    int32
	hInstance     uintptr
	hIcon         uintptr
	hCursor       uintptr
	hbrBackground uintptr
	lpszMenuName  uintptr
	lpszClassName uintptr
	hIconSm       uintptr
}

type msg struct {
	hwnd    uintptr
	message uint32
	wParam  uintptr
	lParam  uintptr
	time    uint32
	pt      point
}

// ── Win32 API ───────────────────────────────────────────────
var (
	// user32 复用 platform_windows.go 里已声明的同名变量
	shell32  = syscall.NewLazyDLL("shell32.dll")
	kernel32 = syscall.NewLazyDLL("kernel32.dll")

	procRegisterClassEx    = user32.NewProc("RegisterClassExW")
	procCreateWindowEx     = user32.NewProc("CreateWindowExW")
	procDefWindowProc      = user32.NewProc("DefWindowProcW")
	procGetMessage         = user32.NewProc("GetMessageW")
	procTranslateMessage   = user32.NewProc("TranslateMessage")
	procDispatchMessage    = user32.NewProc("DispatchMessageW")
	procPostQuitMessage    = user32.NewProc("PostQuitMessage")
	procLoadIcon           = user32.NewProc("LoadIconW")
	procLoadImage          = user32.NewProc("LoadImageW")
	procCreatePopupMenu    = user32.NewProc("CreatePopupMenu")
	procAppendMenu         = user32.NewProc("AppendMenuW")
	procTrackPopupMenu     = user32.NewProc("TrackPopupMenu")
	procGetCursorPos       = user32.NewProc("GetCursorPos")
	procSetForegroundWindow = user32.NewProc("SetForegroundWindow")
	procPostMessage        = user32.NewProc("PostMessageW")
	procGetModuleHandle    = kernel32.NewProc("GetModuleHandleW")
	procGetConsoleWindow   = kernel32.NewProc("GetConsoleWindow")
	procShowWindow         = user32.NewProc("ShowWindow")
	procShellNotifyIcon    = shell32.NewProc("Shell_NotifyIconW")
	procShellExecute       = shell32.NewProc("ShellExecuteW")
)

// 托盘唯一实例的状态
var tray struct {
	hwnd      uintptr
	hicon     uintptr
	iconPath  string
	procInst  uintptr
	wndProcCB uintptr // 保活，防止 GC 回收回调
	quit      chan struct{}
}

// galleryURL 返回要打开的壁纸墙地址（环境变量可覆盖）
func galleryURL() string {
	if v := os.Getenv("WALLPAPER_GALLERY_URL"); v != "" {
		return v
	}
	return defaultGalleryURL
}

/** 把内嵌 ICO 释放到安装目录，返回路径 */
func ensureTrayIcon() string {
	if tray.iconPath != "" {
		if _, err := os.Stat(tray.iconPath); err == nil {
			return tray.iconPath
		}
	}
	dir := installDir()
	_ = os.MkdirAll(dir, 0o755)
	p := filepath.Join(dir, "tray.ico")
	if err := os.WriteFile(p, trayIconBytes, 0o644); err == nil {
		tray.iconPath = p
	}
	return tray.iconPath
}

/** 是否启用托盘：Windows 默认开，WALLPAPER_AGENT_NOTRAY=1 可关掉回到纯前台模式 */
func trayEnabled() bool {
	return os.Getenv("WALLPAPER_AGENT_NOTRAY") != "1"
}

/** 加载托盘图标 HICON */
func loadTrayIcon() uintptr {
	if p := ensureTrayIcon(); p != "" {
		p16, err := syscall.UTF16PtrFromString(p)
		if err == nil {
			h, _, _ := procLoadImage.Call(0, uintptr(unsafe.Pointer(p16)), imageIcon, 16, 16, lrLoadFromFile|lrShared)
			if h != 0 {
				return h
			}
		}
	}
	// 兜底：系统默认应用图标（IDI_APPLICATION = 32512）
	h, _, _ := procLoadIcon.Call(0, 32512)
	return h
}

/** 打开壁纸墙 */
func openGallery() {
	u, err := syscall.UTF16PtrFromString(galleryURL())
	if err != nil {
		return
	}
	verb, _ := syscall.UTF16PtrFromString("open")
	procShellExecute.Call(0, uintptr(unsafe.Pointer(verb)), uintptr(unsafe.Pointer(u)), 0, 0, 1 /*SW_SHOWNORMAL*/)
}

/** 弹出右键菜单并处理选择 */
func showTrayMenu() {
	hMenu, _, _ := procCreatePopupMenu.Call()
	if hMenu == 0 {
		return
	}
	appendItem := func(flags, id uintptr, text string) {
		p, err := syscall.UTF16PtrFromString(text)
		if err != nil {
			return
		}
		procAppendMenu.Call(hMenu, flags, id, uintptr(unsafe.Pointer(p)))
	}
	appendItem(mfString, menuOpen, "打开壁纸墙")
	appendItem(mfString, menuHot, "重新唤起代理")
	appendItem(mfSeparator, 0, "")
	appendItem(mfString, menuExit, "退出")

	var pt point
	procGetCursorPos.Call(uintptr(unsafe.Pointer(&pt)))
	// 先置前，菜单才会在点空白处时正常消失
	procSetForegroundWindow.Call(tray.hwnd)
	cmd, _, _ := procTrackPopupMenu.Call(hMenu, tpmRightAlign|tpmReturnCmd|tpmRightButton|tpmNonNotify,
		uintptr(pt.X), uintptr(pt.Y), 0, tray.hwnd, 0)
	procPostMessage.Call(tray.hwnd, 0x0000 /*WM_NULL*/, 0, 0)

	switch int(cmd) {
	case menuOpen:
		openGallery()
	case menuHot:
		// 通过 wallpaper:// 自唤起：既证明协议注册正常，也顺带确保服务在跑
		openScheme("wallpaper://ping?from=tray")
	case menuExit:
		exitTray()
	}
}

/** 用 ShellExecute 打开自定义协议（与网页 a.click 等效） */
func openScheme(raw string) {
	u, err := syscall.UTF16PtrFromString(raw)
	if err != nil {
		return
	}
	procShellExecute.Call(0, 0, uintptr(unsafe.Pointer(u)), 0, 0, swHide)
}

/** 优雅退出：移除图标 + 结束消息循环 */
func exitTray() {
	if tray.hwnd != 0 {
		var nid notifyIconData
		nid.cbSize = uint32(unsafe.Sizeof(nid))
		nid.hwnd = tray.hwnd
		nid.uID = 1
		procShellNotifyIcon.Call(nimDelete, uintptr(unsafe.Pointer(&nid)))
		procPostMessage.Call(tray.hwnd, wmDestroy, 0, 0)
	}
	if tray.quit != nil {
		close(tray.quit)
	}
}

/** 托盘窗口过程。注意：syscall.NewCallback 要求所有参数都是 uintptr */
func trayWndProc(hwnd uintptr, umsg uintptr, wParam, lParam uintptr) uintptr {
	msg := uint32(umsg)
	switch msg {
	case wmAppTray:
		switch lParam {
		case wmLButtonUp:
			// 单击打开壁纸墙（最常用），双击与右键是补充入口
			openGallery()
		case wmLButtonDblclk:
			openGallery()
		case wmRButtonUp:
			showTrayMenu()
		}
		return 0
	case wmCommand:
		switch int(wParam & 0xffff) {
		case menuOpen:
			openGallery()
		case menuExit:
			exitTray()
		}
		return 0
	case wmDestroy:
		var nid notifyIconData
		nid.cbSize = uint32(unsafe.Sizeof(nid))
		nid.hwnd = hwnd
		nid.uID = 1
		procShellNotifyIcon.Call(nimDelete, uintptr(unsafe.Pointer(&nid)))
		procPostQuitMessage.Call(0)
		return 0
	}
	ret, _, _ := procDefWindowProc.Call(hwnd, umsg, wParam, lParam)
	return ret
}

/**
 * 启动托盘消息循环（阻塞）。
 * HTTP 服务已经在别的 goroutine 跑起来了，这里只管图标和消息。
 */
func runTray() int {
	// 隐藏控制台黑框，做成真正的「后台类型」——只留托盘图标。
	// 注意：进入这里说明是 --serve/双击启动的常驻模式；--status/--help 等
	// 一次性命令不会走 runTray，所以它们的输出不受影响。
	if h, _, _ := procGetConsoleWindow.Call(); h != 0 {
		procShowWindow.Call(h, swHide)
	}

	tray.procInst, _, _ = procGetModuleHandle.Call(0)
	tray.wndProcCB = syscall.NewCallback(trayWndProc)

	className, err := syscall.UTF16PtrFromString("WallpaperAgentTrayClass")
	if err != nil {
		return -1
	}
	wc := wndClassExW{
		cbSize:        uint32(unsafe.Sizeof(wndClassExW{})),
		style:         0x0008, // CS_DBLCLKS —— 不设这个，窗口收不到双击消息
		lpfnWndProc:   tray.wndProcCB,
		hInstance:     tray.procInst,
		lpszClassName: uintptr(unsafe.Pointer(className)),
	}
	if _, _, err := procRegisterClassEx.Call(uintptr(unsafe.Pointer(&wc))); err != nil && err != syscall.Errno(0) {
		// ERROR_CLASS_ALREADY_EXISTS(1410) 可忽略；其它错误也尽量继续
		_ = err
	}

	hwnd, _, _ := procCreateWindowEx.Call(0,
		uintptr(unsafe.Pointer(className)), 0, 0, 0, 0, 0, 0, 0, 0, tray.procInst, 0)
	if hwnd == 0 {
		return -1
	}
	tray.hwnd = hwnd
	tray.hicon = loadTrayIcon()
	tray.quit = make(chan struct{})

	var nid notifyIconData
	nid.cbSize = uint32(unsafe.Sizeof(nid))
	nid.hwnd = hwnd
	nid.uID = 1
	nid.uFlags = nifMessage | nifIcon | nifTip
	nid.uCallbackMessage = wmAppTray
	nid.hIcon = tray.hicon
	tip := "壁纸一键换 · 本机代理（右键菜单）"
	copy(nid.szTip[:], syscall.StringToUTF16(tip))
	procShellNotifyIcon.Call(nimAdd, uintptr(unsafe.Pointer(&nid)))

	// 消息循环：GetMessage 返回 0(WM_QUIT) 时退出
	var m msg
	for {
		r, _, _ := procGetMessage.Call(uintptr(unsafe.Pointer(&m)), 0, 0, 0)
		if int32(r) <= 0 {
			break
		}
		procTranslateMessage.Call(uintptr(unsafe.Pointer(&m)))
		procDispatchMessage.Call(uintptr(unsafe.Pointer(&m)))
	}
	return 0
}

/**
 * serveWithTray 供 startServer 在 Windows 下调用：
 * 本函数不返回（阻塞在消息循环）。HTTP 服务须由调用方先在 goroutine 里启动。
 */
func serveWithTray(_ string, _ *http.ServeMux) {
	// 给 HTTP 服务一点时间真正监听，再挂托盘
	go func() {
		for i := 0; i < 40; i++ {
			if probe() {
				break
			}
			time.Sleep(100 * time.Millisecond)
		}
	}()
	_ = runTray()
}
