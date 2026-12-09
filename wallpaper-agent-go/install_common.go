package main

import (
	"fmt"
	"io"
	"net/url"
	"os"
	"path/filepath"
	"strings"
)

type schemeUrl struct {
	action string
	target string
}

/** 解析 wallpaper://set?url=... / wallpaper://ping */
func parseSchemeUrl(raw string) (*schemeUrl, error) {
	u, err := url.Parse(raw)
	if err != nil {
		return nil, err
	}
	action := u.Host
	if action == "" {
		action = strings.Trim(u.Path, "/")
	}
	return &schemeUrl{action: action, target: u.Query().Get("url")}, nil
}

func sameFile(a, b string) bool {
	ia, ea := os.Stat(a)
	ib, eb := os.Stat(b)
	if ea != nil || eb != nil {
		return false
	}
	return os.SameFile(ia, ib)
}

// copyFile 把 src 写到 dst。
//
// 关键：先写同目录的临时文件，再 rename 过去，绝不能直接 O_TRUNC 覆盖。
// 因为旧版本可能正被 systemd / launchd 运行着，Linux 会返回
// ETXTBSY（text file busy）导致升级失败 —— 用户会看到「更新了还是旧版」。
// rename 是原子的：老进程继续用旧 inode，新启动的拿新文件。
func copyFile(src, dst string) error {
	in, err := os.Open(src)
	if err != nil {
		return err
	}
	defer in.Close()

	tmp := dst + ".new"
	out, err := os.OpenFile(tmp, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o755)
	if err != nil {
		return err
	}
	if _, err := io.Copy(out, in); err != nil {
		out.Close()
		os.Remove(tmp)
		return err
	}
	if err := out.Close(); err != nil {
		os.Remove(tmp)
		return err
	}
	if err := os.Rename(tmp, dst); err != nil {
		os.Remove(tmp)
		// Windows 不允许 rename 覆盖正在运行的 exe，
		// 由调用方先停掉服务再重试。
		return err
	}
	return nil
}

/**
 * 安装：
 *   ① 把自身二进制拷到固定目录（否则用户把下载文件删了就失效）
 *   ② 交给各平台注册开机自启 + wallpaper:// 协议
 */
func cmdInstall() error {
	target := installedExePath()
	if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
		return err
	}
	step(1, 4, "拷贝本体到固定目录")
	if !sameFile(exePath, target) {
		if err := copyFile(exePath, target); err != nil {
			// 多半是旧版正在运行、文件被占用（Windows 必然，Linux 上
			// 也已经用 rename 规避了 ETXTBSY）。停掉服务再试一次。
			fmt.Println("         （旧版还在运行，先停掉再更新…）")
			stopService()
			if err2 := copyFile(exePath, target); err2 != nil {
				return fmt.Errorf("拷贝失败：%w", err2)
			}
		}
		os.Chmod(target, 0o755)
	}
	fmt.Printf("         %s\n", target)

	if err := platformInstall(target); err != nil {
		return err
	}

	fmt.Println("\n✅ 安装完成")
	fmt.Println("   以后开机自动常驻；浏览器点「一键启动代理」也能随时唤回。")
	fmt.Printf("   日志：%s\n\n", filepath.Join(filepath.Dir(target), "agent.log"))
	return nil
}

func cmdUninstall() error {
	step(1, 2, "注销开机自启与 wallpaper:// 协议")
	if err := platformUninstall(); err != nil {
		fmt.Printf("    （部分清理失败，可忽略：%v）\n", err)
	}
	step(2, 2, "删除安装目录")
	os.RemoveAll(filepath.Dir(installedExePath()))
	fmt.Println("\n✅ 已卸载\n")
	return nil
}
