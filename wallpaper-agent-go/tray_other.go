//go:build !windows

package main

import "net/http"

// 非 Windows 平台没有系统托盘需求，前台跑服务即可。
// WALLPAPER_AGENT_NOTRAY 只对 Windows 有意义。

func trayEnabled() bool { return false }

// serveWithTray 在非 Windows 上是不可达的占位桩（main 里 runtime.GOOS 判断已拦住），
// 仅为满足编译期符号解析。
func serveWithTray(_ string, _ *http.ServeMux) {}
