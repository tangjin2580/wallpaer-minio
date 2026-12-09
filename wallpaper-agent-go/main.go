// 壁纸一键换 · 本地代理（Go 版）
//
// 存在的意义：浏览器沙箱里网页 JS 碰不到系统，但可以往 localhost 发 HTTP 请求。
// 所以把「调系统换壁纸」这件事甩给跑在本机的小代理，网页点按钮 -> 代理干活。
//
// 相比 Node 版的最大好处：Go 交叉编译出的是**零依赖单文件二进制**，
// 目标机器不用装 Node / 不用装任何运行时，下载下来直接跑。
//
// 接口：
//   GET  /health    健康状态
//   GET  /current   当前壁纸（仅 macOS）
//   POST /set       下载图片并设为桌面壁纸  {"url":"..."}
//   GET  /set?url=  同上，方便直接敲地址调试
//
// 用法：
//   wallpaper-agent              双击即安装：未装则先装再启动，已装则直接启动
//   wallpaper-agent --install    拷到固定目录 + 开机自启 + 注册 wallpaper://
//   wallpaper-agent --uninstall  卸载
//   wallpaper-agent --status     查看状态
//   wallpaper-agent --serve      纯服务模式（供 launchd/systemd/计划任务调用）
//   wallpaper-agent --help       帮助
package main

import (
	"bufio"
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"time"
)

const (
	appName = "WallpaperAgent"
	scheme  = "wallpaper"
	version = "1.0.0"
)

var (
	port        = 5899
	allowOrigin = "*"
	token       = ""
	keepLast    = 30
	storeDir    string
	exePath     string // 当前可执行文件的绝对路径
)

func initConfig() {
	if v := os.Getenv("WALLPAPER_AGENT_PORT"); v != "" {
		if n, err := strconv.Atoi(v); err == nil && n > 0 && n < 65536 {
			port = n
		}
	}
	if v := os.Getenv("WALLPAPER_AGENT_ORIGIN"); v != "" {
		allowOrigin = v
	}
	token = os.Getenv("WALLPAPER_AGENT_TOKEN")
	if v := os.Getenv("WALLPAPER_AGENT_KEEP"); v != "" {
		if n, err := strconv.Atoi(v); err == nil && n >= 0 {
			keepLast = n
		}
	}
	home, err := os.UserHomeDir()
	if err != nil {
		home = "."
	}
	storeDir = filepath.Join(home, ".wallpaper-agent", "wallpapers")
	exePath, _ = os.Executable()
	if p, err := filepath.EvalSymlinks(exePath); err == nil {
		exePath = p
	}
}

// ────────────────────────────────────────────────────────────
// 工具
// ────────────────────────────────────────────────────────────

func hasBin(name string) bool {
	_, err := exec.LookPath(name)
	return err == nil
}

func step(n, total int, msg string) {
	fmt.Printf("  [%d/%d] %s\n", n, total, msg)
}

func ensureStoreDir() {
	os.MkdirAll(storeDir, 0o755)
}

/** 只保留最近 keepLast 张，避免壁纸目录无限膨胀 */
func rotateOldWallpapers() {
	if keepLast <= 0 {
		return
	}
	entries, err := os.ReadDir(storeDir)
	if err != nil {
		return
	}
	type fi struct {
		path string
		t    time.Time
	}
	var list []fi
	for _, e := range entries {
		if e.IsDir() {
			continue
		}
		info, err := e.Info()
		if err != nil {
			continue
		}
		list = append(list, fi{filepath.Join(storeDir, e.Name()), info.ModTime()})
	}
	if len(list) <= keepLast {
		return
	}
	// 按修改时间从新到旧
	for i := 0; i < len(list); i++ {
		for j := i + 1; j < len(list); j++ {
			if list[j].t.After(list[i].t) {
				list[i], list[j] = list[j], list[i]
			}
		}
	}
	for _, f := range list[keepLast:] {
		os.Remove(f.path)
	}
}

func guessExt(contentType, url string) string {
	ct := strings.ToLower(contentType)
	switch {
	case strings.Contains(ct, "jpeg"), strings.Contains(ct, "jpg"):
		return ".jpg"
	case strings.Contains(ct, "png"):
		return ".png"
	case strings.Contains(ct, "webp"):
		return ".webp"
	case strings.Contains(ct, "gif"):
		return ".gif"
	case strings.Contains(ct, "bmp"):
		return ".bmp"
	}
	// 从 URL 后缀兜底
	clean := url
	if i := strings.IndexAny(clean, "?#"); i >= 0 {
		clean = clean[:i]
	}
	ext := strings.ToLower(filepath.Ext(clean))
	switch ext {
	case ".jpg", ".jpeg", ".png", ".webp", ".gif", ".bmp":
		return ext
	}
	return ".jpg"
}

/** 下载图片到壁纸目录，返回本地绝对路径 */
func downloadToTemp(imageURL string) (string, error) {
	ensureStoreDir()
	client := &http.Client{Timeout: 30 * time.Second}
	resp, err := client.Get(imageURL)
	if err != nil {
		return "", fmt.Errorf("下载失败：%w", err)
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return "", fmt.Errorf("下载失败：HTTP %d", resp.StatusCode)
	}
	ext := guessExt(resp.Header.Get("Content-Type"), imageURL)
	name := fmt.Sprintf("wp_%d%s", time.Now().UnixNano(), ext)
	dst := filepath.Join(storeDir, name)
	f, err := os.Create(dst)
	if err != nil {
		return "", err
	}
	if _, err := io.Copy(f, resp.Body); err != nil {
		f.Close()
		os.Remove(dst)
		return "", err
	}
	f.Close()
	return dst, nil
}

// ────────────────────────────────────────────────────────────
// HTTP 服务
// ────────────────────────────────────────────────────────────

func corsHeaders(w http.ResponseWriter, r *http.Request) {
	origin := allowOrigin
	if origin == "*" {
		if o := r.Header.Get("Origin"); o != "" {
			origin = o
		}
	}
	w.Header().Set("Access-Control-Allow-Origin", origin)
	w.Header().Set("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
	w.Header().Set("Access-Control-Allow-Headers", "Content-Type, x-wallpaper-token")
	w.Header().Set("Access-Control-Max-Age", "86400")
	w.Header().Set("Vary", "Origin")
}

func sendJSON(w http.ResponseWriter, r *http.Request, status int, obj map[string]interface{}) {
	corsHeaders(w, r)
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	json.NewEncoder(w).Encode(obj)
}

func authorized(r *http.Request) bool {
	if token == "" {
		return true
	}
	return r.Header.Get("x-wallpaper-token") == token
}

/** 执行「下载 + 设为壁纸」 */
func doSet(w http.ResponseWriter, r *http.Request, imageURL string) {
	if imageURL == "" {
		sendJSON(w, r, 400, map[string]interface{}{"ok": false, "error": "缺少 url 参数"})
		return
	}
	if !strings.HasPrefix(imageURL, "http://") && !strings.HasPrefix(imageURL, "https://") {
		sendJSON(w, r, 400, map[string]interface{}{"ok": false, "error": "url 必须是 http/https 地址"})
		return
	}
	start := time.Now()
	file, err := downloadToTemp(imageURL)
	if err != nil {
		sendJSON(w, r, 500, map[string]interface{}{"ok": false, "error": err.Error()})
		return
	}
	method, err := setWallpaper(file)
	if err != nil {
		sendJSON(w, r, 500, map[string]interface{}{"ok": false, "error": err.Error()})
		return
	}
	rotateOldWallpapers()
	sendJSON(w, r, 200, map[string]interface{}{
		"ok":      true,
		"method":  method,
		"file":    file,
		"current": file,
		"elapsed": fmt.Sprintf("%.2fs", time.Since(start).Seconds()),
	})
}

func startServer() {
	// 端口已被占用 → 说明已有实例在跑。
	// 不能简单退出：launchd / systemd 的 KeepAlive 会立刻把它拉起来，
	// 然后再因端口占用退出，形成「疯狂重启」循环。
	// 正确做法是进入待命：保持进程存活，等端口释放后自动接管。
	if probe() {
		fmt.Printf("⚠️  端口 %d 已被占用（多半是另一个实例在运行）\n", port)
		fmt.Println("    本实例进入待命，每 5 秒探一次，端口释放后自动接管。")
		for probe() {
			time.Sleep(5 * time.Second)
		}
		fmt.Println("    端口已释放，开始接管…")
	}

	mux := http.NewServeMux()

	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodOptions {
			corsHeaders(w, r)
			w.WriteHeader(204)
			return
		}
		if !authorized(r) {
			sendJSON(w, r, 401, map[string]interface{}{"ok": false, "error": "口令不正确"})
			return
		}

		switch r.URL.Path {
		case "/health":
			err := probeWallpaperSupport()
			sendJSON(w, r, 200, map[string]interface{}{
				"ok":        true,
				"service":   "wallpaper-agent",
				"version":   version,
				"platform":  platformName(),
				"arch":      runtime.GOARCH,
				"runtime":   "go",
				"supported": err == nil,
				"reason":    errReason(err),
				"port":      port,
			})

		case "/current":
			cur := currentWallpaper()
			sendJSON(w, r, 200, map[string]interface{}{"ok": true, "current": cur})

		case "/set":
			if r.Method == http.MethodGet {
				doSet(w, r, r.URL.Query().Get("url"))
				return
			}
			if r.Method != http.MethodPost {
				sendJSON(w, r, 405, map[string]interface{}{"ok": false, "error": "请用 POST 或 GET"})
				return
			}
			body, _ := io.ReadAll(io.LimitReader(r.Body, 1<<20))
			var payload struct {
				URL string `json:"url"`
			}
			if err := json.Unmarshal(body, &payload); err != nil || payload.URL == "" {
				// 容错：body 不是 JSON 时，把原始内容当 URL
				s := strings.TrimSpace(string(body))
				if strings.HasPrefix(s, "http") {
					payload.URL = s
				} else {
					sendJSON(w, r, 400, map[string]interface{}{"ok": false, "error": "请求体需为 {\"url\":\"...\"}"})
					return
				}
			}
			doSet(w, r, payload.URL)

		default:
			sendJSON(w, r, 404, map[string]interface{}{"ok": false, "error": "未找到接口"})
		}
	})

	addr := fmt.Sprintf("%s:%d", "127.0.0.1", port)
	line := strings.Repeat("─", 52)
	fmt.Println(line)
	fmt.Println("  壁纸一键换 · 本地代理已启动（Go 版 " + version + "）")
	fmt.Println(line)
	fmt.Printf("  监听地址   http://%s\n", addr)
	fmt.Printf("  当前平台   %s (%s)\n", platformName(), runtime.GOARCH)
	fmt.Printf("  壁纸存放   %s\n", storeDir)
	fmt.Printf("  CORS 源    %s%s\n", allowOrigin, func() string {
		if allowOrigin == "*" {
			return "  ⚠️ 对所有网页开放"
		}
		return ""
	}())
	fmt.Printf("  口令保护   %s\n", func() string {
		if token != "" {
			return "已启用"
		}
		return "未启用"
	}())
	fmt.Println(line)
	fmt.Println("  接口一览：")
	fmt.Println("    GET  /health          健康状态")
	fmt.Println("    GET  /current         读取当前壁纸（仅 macOS）")
	fmt.Println("    POST /set  {url}      下载并设为桌面壁纸")
	fmt.Println("    GET  /set?url=...     同上（方便直接敲地址调试）")
	fmt.Println(line)
	fmt.Println("  Ctrl+C 停止")
	fmt.Println()

	ensureStoreDir()

	// Windows 下以「后台托盘」常驻：HTTP 服务放 goroutine，主线程进消息循环。
	// 其余平台（mac/linux）维持原样，前台阻塞跑服务。
	if runtime.GOOS == "windows" && trayEnabled() {
		ln, err := net.Listen("tcp", addr)
		if err != nil {
			fmt.Fprintf(os.Stderr, "启动失败：%v\n", err)
			log.Fatal(err)
		}
		go func() {
			if e := http.Serve(ln, mux); e != nil {
				fmt.Fprintf(os.Stderr, "HTTP 服务退出：%v\n", e)
			}
		}()
		serveWithTray(addr, mux) // 阻塞在托盘消息循环
		return
	}

	if err := http.ListenAndServe(addr, mux); err != nil {
		fmt.Fprintf(os.Stderr, "启动失败：%v\n", err)
		if strings.Contains(err.Error(), "address already in use") ||
			strings.Contains(err.Error(), "已在使用的地址") ||
			strings.Contains(err.Error(), "permission") {
			fmt.Fprintf(os.Stderr, "\n端口 %d 已被占用——通常说明代理已经在跑了。\n", port)
			fmt.Fprintf(os.Stderr, "换端口请用：WALLPAPER_AGENT_PORT=5900 %s\n", filepath.Base(exePath))
		}
		log.Fatal(err)
	}
}

func errReason(err error) string {
	if err == nil {
		return ""
	}
	return err.Error()
}

// ────────────────────────────────────────────────────────────
// 自举：协议唤起时把常驻服务拉起来
// ────────────────────────────────────────────────────────────

func probe() bool {
	client := &http.Client{Timeout: 1200 * time.Millisecond}
	resp, err := client.Get(fmt.Sprintf("http://127.0.0.1:%d/health", port))
	if err != nil {
		return false
	}
	defer resp.Body.Close()
	return resp.StatusCode == 200
}

func ensureServerRunning() bool {
	if probe() {
		return true
	}
	target := installedExePath()
	if _, err := os.Stat(target); err != nil {
		target = exePath
	}
	os.MkdirAll(filepath.Dir(target), 0o755)

	cmd := exec.Command(target)
	cmd.Stdin = nil
	cmd.Stdout = nil
	cmd.Stderr = nil
	cmd.Dir = filepath.Dir(target)
	cmd.SysProcAttr = detachedAttr()
	if err := cmd.Start(); err != nil {
		fmt.Fprintf(os.Stderr, "拉起服务失败：%v\n", err)
		return false
	}
	// 子进程脱离：不等它退出
	go func() { cmd.Wait() }()

	for i := 0; i < 20; i++ {
		time.Sleep(300 * time.Millisecond)
		if probe() {
			return true
		}
	}
	return false
}

/** 被系统以 wallpaper:// 唤起 */
func cmdHandleUrl(raw string) {
	u, err := parseSchemeUrl(raw)
	if err != nil {
		fmt.Fprintf(os.Stderr, "无法识别的 URL：%s\n", raw)
		os.Exit(1)
	}
	action := u.action
	target := u.target

	if action == "set" && target != "" {
		alive := ensureServerRunning()
		if alive {
			payload, _ := json.Marshal(map[string]string{"url": target})
			client := &http.Client{Timeout: 40 * time.Second}
			resp, err := client.Post(
				fmt.Sprintf("http://127.0.0.1:%d/set", port),
				"application/json",
				strings.NewReader(string(payload)),
			)
			if err == nil {
				defer resp.Body.Close()
				var d map[string]interface{}
				if json.NewDecoder(resp.Body).Decode(&d) == nil {
					if ok, _ := d["ok"].(bool); ok {
						fmt.Println("✅ 已设置为桌面壁纸")
						os.Exit(0)
					}
					fmt.Printf("❌ 失败：%v\n", d["error"])
					os.Exit(1)
				}
			}
		}
		// 常驻服务没起来 → 本进程自己把活干了
		ensureStoreDir()
		file, err := downloadToTemp(target)
		if err != nil {
			fmt.Printf("❌ %v\n", err)
			os.Exit(1)
		}
		if method, err := setWallpaper(file); err != nil {
			fmt.Printf("❌ %v\n", err)
			os.Exit(1)
		} else {
			rotateOldWallpapers()
			fmt.Printf("✅ 已设置为桌面壁纸（%s）\n", method)
			os.Exit(0)
		}
	}

	// 没有动作（wallpaper://ping 探活）→ 确保服务在跑即可
	ensureServerRunning()
	fmt.Println("壁纸代理已在运行")
	os.Exit(0)
}

// ────────────────────────────────────────────────────────────
// CLI
// ────────────────────────────────────────────────────────────

func printUsage() {
	base := filepath.Base(exePath)
	fmt.Printf(`
壁纸一键换 · 本地代理（Go 版 %s，零依赖二进制，不需要 Node）

用法：
  %s                    【双击即可】未装则自动安装并启动，已装则直接启动
  %s --install          安装：拷到固定目录 + 开机自启 + 注册 wallpaper://
  %s --uninstall        卸载自启与协议，删除安装目录
  %s --status           查看安装与服务状态
  %s --serve            纯服务模式（供 launchd / systemd / 计划任务调用，不做安装）
  %s --help             显示本帮助

环境变量：
  WALLPAPER_AGENT_PORT=5899       端口
  WALLPAPER_AGENT_ORIGIN=*        CORS 允许的来源（建议写死你的页面地址）
  WALLPAPER_AGENT_TOKEN=xxx       调用口令（设置后请求需带 x-wallpaper-token 头）
  WALLPAPER_AGENT_KEEP=30         保留最近几张下载的壁纸

接口：
  GET  /health     健康状态
  GET  /current    当前壁纸（仅 macOS）
  POST /set        {"url":"图片地址"} 下载并设为桌面壁纸
`, version, base, base, base, base, base, base)
}

func cmdStatus() {
	line := strings.Repeat("─", 52)
	fmt.Println("\n壁纸代理状态")
	fmt.Println(line)
	instPath := installedExePath()
	if _, err := os.Stat(instPath); err == nil {
		fmt.Printf("  安装状态   已安装\n")
		fmt.Printf("  安装位置   %s\n", instPath)
	} else {
		fmt.Printf("  安装状态   未安装（当前为直接运行）\n")
	}
	fmt.Printf("  当前平台   %s (%s/%s)\n", platformName(), runtime.GOOS, runtime.GOARCH)
	fmt.Printf("  监听端口   %d\n", port)
	if probe() {
		fmt.Printf("  服务状态   ✅ 运行中\n")
	} else {
		fmt.Printf("  服务状态   ❌ 未运行\n")
	}
	printPlatformStatus()
	fmt.Println(line + "\n")
}

func main() {
	initConfig()

	args := os.Args[1:]
	for _, a := range args {
		// 只要出现 wallpaper:// 就当作协议唤起，优先级最高
		if strings.HasPrefix(strings.ToLower(a), scheme+"://") {
			cmdHandleUrl(a)
			return
		}
	}

	for _, a := range args {
		switch a {
		case "--install":
			if err := cmdInstall(); err != nil {
				fmt.Fprintf(os.Stderr, "\n❌ 安装失败：%v\n", err)
				os.Exit(1)
			}
			return
		case "--uninstall":
			if err := cmdUninstall(); err != nil {
				fmt.Fprintf(os.Stderr, "\n❌ 卸载失败：%v\n", err)
				os.Exit(1)
			}
			return
		case "--status":
			cmdStatus()
			return
		case "--help", "-h":
			printUsage()
			return
		case "--version":
			fmt.Printf("wallpaper-agent %s (%s/%s)\n", version, runtime.GOOS, runtime.GOARCH)
			return
		case "--serve":
			// 被 launchd / systemd / 计划任务拉起。
			// 必须显式带这个参数，好让「无参数运行」唯一地代表用户手动启动，
			// 从而触发下面的双击即安装逻辑，不会产生歧义。
			startServer()
			return
		}
	}

	// 无参数：用户双击或从终端直接运行 → 双击即安装
	cmdAuto()
}

// cmdAuto 是「双击一下就搞定」的入口。
// 未安装 → 先自动装一遍再跑服务；已安装但版本不同 → 更新后重启服务；
// 已是最新 → 直接跑服务。这样从浏览器下载后双击即完成全部配置，不需要敲任何命令。
func cmdAuto() {
	if !sameAsInstalled() {
		fmt.Println()
		fmt.Println("正在配置本地代理…（等同于执行一次 --install）")
		if err := cmdInstall(); err != nil {
			fmt.Fprintf(os.Stderr, "\n❌ 自动配置失败：%v\n", err)
			fmt.Fprintf(os.Stderr, "   可手动执行：%s --install\n", filepath.Base(exePath))
			pauseIfInteractive()
			os.Exit(1)
		}
	}
	startServer()
}

// sameAsInstalled 判断「当前运行的这个二进制」是不是就是已安装的那一份。
//
// 为什么必须比内容而不是只看文件在不在：用户下载新版本后双击，
// 如果只判断「已安装」就跳过安装，系统服务跑的还是旧版 ——
// 表现出来就是「我明明更新了，怎么还是老毛病」的假升级。
func sameAsInstalled() bool {
	ia, ea := os.Stat(exePath)
	ib, eb := os.Stat(installedExePath())
	if ea != nil || eb != nil {
		return false
	}
	if os.SameFile(ia, ib) { // 同一个文件，直接认定一致
		return true
	}
	if ia.Size() != ib.Size() {
		return false
	}
	return fileSHA256(exePath) == fileSHA256(installedExePath())
}

func fileSHA256(p string) string {
	f, err := os.Open(p)
	if err != nil {
		return ""
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return ""
	}
	return fmt.Sprintf("%x", h.Sum(nil))
}

// pauseIfInteractive 在 Windows 上很关键：双击 exe 时一旦进程退出，
// 控制台窗口会立刻消失，错误信息根本来不及看。这里等一次按键。
func pauseIfInteractive() {
	if runtime.GOOS != "windows" {
		return
	}
	fmt.Print("\n按回车键关闭窗口…")
	bufio.NewReader(os.Stdin).ReadString('\n')
}
