<?php
/**
 * 直出壁纸端点（第三方壁纸工具专用）
 *
 * 特点：
 *   - 访问即返回「图片字节流」本身，Content-Type 为 image/*
 *     不是 JSON、不是 302 重定向、不是 HTML 页面
 *   - 每次请求随机换一张；响应带 no-store，保证第三方每次刷新/定时轮询都拿到新图
 *   - 流式输出，不把整张图缓冲进 PHP 内存（几 MB 原图也安全）
 *
 * 去黑边（关键能力）：
 *   壁纸引擎若用「fit / contain」模式铺图，当图片比例与屏幕不符时会在两侧/上下
 *   补黑边。本端点支持把图片按目标比例做「等比覆盖裁剪(cover)」后再输出，
 *   让图片恰好填满屏幕，黑边消失。
 *
 *     ?ar=16:9      → 裁成 16:9（横屏桌面常见）
 *     ?ar=9:16      → 裁成 9:16（手机竖屏常见）
 *     ?ar=21:9      → 裁成 21:9（带鱼屏）
 *     ?ar=1:1       → 裁成 1:1
 *     ?ar=1920x1080 → 也支持用分辨率表示（自动换算比例）
 *
 *   不传 ar 时：
 *     - 若带了 orientation=portrait/landscape，自动按 9:16 / 16:9 裁剪（最常用）
 *     - 否则默认按 16:9 桌面比例裁剪直出（裸 URL 即「直接铺满」横屏显示器，无黑边）
 *
 *   想要「完全不裁剪的原始图」：加 crop=0（或 false / no / off）
 *     /wallpaper.php?crop=0   → 原图直出，比例由调用方自己处理
 *
 * 其它用法：
 *   /wallpaper.php                              → 随机一张（不限方向）
 *   /wallpaper.php?orientation=landscape        → 只出横屏（电脑桌面）
 *   /wallpaper.php?orientation=portrait         → 只出竖屏（手机壁纸）
 *   /wallpaper.php?orientation=auto             → 按请求方 UA 自动判断
 *   /wallpaper.php?mode=chevereto&album=二次元   → 指定图源 / 相册
 *   /wallpaper.php?size=md                      → 中等尺寸（省流量，适合手机）
 *   /wallpaper.php?max=3840                     → 裁剪后最长边上限（默认 2560，不放大）
 *
 * random.php 支持的筛选参数（orientation / mode / album / size）均可原样透传。
 * 注意：一旦启用 ar 裁剪，size 参数被忽略（裁剪需要原图/高清图以保证质量）。
 *
 * 第三方接入：把这个完整 URL 直接填进壁纸工具的「图片 URL / 壁纸源」即可。
 */

require_once __DIR__ . '/lib_image.php';

ob_implicit_flush(1);
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: *");

// 关键：禁止任何层级的缓存。
// 本 URL 每次返回不同的图，一旦被缓存（浏览器 / 代理 / 壁纸工具本地缓存）
// 就会长期停留在同一张，失去「每次刷新换一张」的意义。
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$minio = [
    'endpoint' => 'http://192.168.31.5:9000',
    'bucket'   => 'picture',
];

// ============================================================
// 1. 选一张随机图
//    内部回环调用 random.php?format=json，复用其全部筛选逻辑
//    （图源模式 / 相册 / 横竖屏），本文件不再重复实现选图。
// ============================================================
$port = (int)($_SERVER['SERVER_PORT'] ?? 9999);

$q = $_GET;
$q['format'] = 'json';                             // 只要 JSON，避开 HTML 浏览页与重定向
unset($q['view'], $q['html'], $q['raw'], $q['img']); // 去掉仅影响展示形态的参数

$inner_url = "http://127.0.0.1:{$port}/random.php?" . http_build_query($q);

// 透传原始 UA，让 orientation=auto 能按真实设备判断
$ua = $_SERVER['HTTP_USER_AGENT'] ?? 'wallpaper.php';

$ch = curl_init($inner_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_FOLLOWLOCATION => false, // JSON 模式不重定向，显式关闭避免意外跟随
    CURLOPT_HTTPHEADER     => ["User-Agent: {$ua}"],
]);
$raw  = curl_exec($ch);
$errno = curl_errno($ch);
$err   = curl_error($ch);
curl_close($ch);

if ($errno !== 0 || $raw === false) {
    http_response_code(502);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode([
        'error'   => true,
        'message' => "选图失败: {$err}",
        'data'    => null,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode($raw, true);
if (!is_array($data) || empty($data['key'])) {
    http_response_code(502);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode([
        'error'   => true,
        'message' => '选图失败：random.php 未返回有效 key',
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$key = (string)$data['key'];

// ============================================================
// 2. 目标宽高比（去黑边）
//    crop=0 优先（完全不裁剪）> ar 显式 > orientation 推断 > 默认 16:9
// ============================================================
// 是否允许裁剪：crop=0/false/no/off 时关闭一切裁剪，直出原图
$crop_enabled = true;
if (isset($_GET['crop'])) {
    $cv = strtolower(trim((string)$_GET['crop']));
    if (in_array($cv, ['0', 'false', 'no', 'off'], true)) {
        $crop_enabled = false;
    }
}

$target_ratio = null;

if (!$crop_enabled) {
    // 调用方明确要原图：不做任何比例处理
    $target_ratio = null;
} elseif (!empty($_GET['ar'])) {
    $ar = (string)$_GET['ar'];
    if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*[:xX]\s*(\d+(?:\.\d+)?)\s*$/', $ar, $m)) {
        $a = (float)$m[1];
        $b = (float)$m[2];
        if ($a > 0 && $b > 0) {
            $target_ratio = $a / $b;
        }
    }
} elseif (!empty($_GET['orientation'])) {
    $orient = strtolower((string)$_GET['orientation']);
    if ($orient === 'portrait') {
        $target_ratio = 9 / 16;   // 竖屏手机最常用
    } elseif ($orient === 'landscape') {
        $target_ratio = 16 / 9;   // 横屏桌面最常用
    }
} else {
    // 「直接铺满」：裸 URL 即按 16:9 桌面比例覆盖裁剪，无黑边
    $target_ratio = 16 / 9;
}

// 裁剪后最长边上限（不放大，仅缩小以控制体积）
$max_side = 2560;
if (!empty($_GET['max'])) {
    $ms = (int)$_GET['max'];
    if ($ms >= 320 && $ms <= 7680) {
        $max_side = $ms;
    }
}

// 附带图片元信息，便于调试
header("X-Wallpaper-Key: " . rawurlencode($key));
if (!empty($data['album_name'])) {
    header("X-Wallpaper-Album: " . rawurlencode((string)$data['album_name']));
}
if (isset($data['width'], $data['height']) && $data['width']) {
    header("X-Wallpaper-Size: {$data['width']}x{$data['height']}");
}
if ($target_ratio !== null) {
    header("X-Wallpaper-Crop: " . sprintf("%.4f", $target_ratio));
}

// ============================================================
// 3a. 需要按目标比例裁剪 → cover 裁剪后直出
// ============================================================
if ($target_ratio !== null) {
    // 4K/8K 原图解码要吃 100~200MB，默认 128M 会直接 500
    @ini_set('memory_limit', '512M');
    $dot  = strrpos($key, '.');
    $base = $dot !== false ? substr($key, 0, $dot) : $key;
    $ext  = $dot !== false ? substr($key, $dot + 1) : 'jpg';

    // 优先用原图（保证裁剪质量），原图缺失则退化为 md 变体
    $bin = fetch_minio_bytes("{$minio['endpoint']}/{$minio['bucket']}/{$key}");
    if ($bin === null) {
        $bin = fetch_minio_bytes("{$minio['endpoint']}/{$minio['bucket']}/{$base}.md.{$ext}");
    }

    if ($bin !== null) {
        // 服务端裁剪缓存（10 分钟）
        $cache_path = wallpaper_crop_cache_path($key, $target_ratio, $max_side);
        $cached = (is_file($cache_path) && (time() - filemtime($cache_path) < 600))
            ? @file_get_contents($cache_path)
            : null;

        if ($cached === null || $cached === false) {
            $cropped = cover_crop_to_ratio($bin, $target_ratio, $max_side);
            if ($cropped !== null) {
                $cached = $cropped['data'];
                @file_put_contents($cache_path, $cached);
                header("X-Wallpaper-Crop-Type: " . $cropped['type']);
            }
        } else {
            // 缓存命中：仍尝试推断类型
            $info = @getimagesizefromstring($cached);
            header("X-Wallpaper-Crop-Type: " . ($info['mime'] ?? 'unknown'));
        }

        if ($cached !== null && $cached !== false) {
            $ctype = (($info ?? @getimagesizefromstring($cached))['mime']) ?? 'image/jpeg';
            header("Content-Type: {$ctype}");
            header("Content-Length: " . strlen($cached));
            echo $cached;
            exit;
        }
        // 裁剪失败（格式不支持等）→ 落到下方直出原图
    }
    // 取不到图或裁剪失败：退化为普通直出
    $size = 'original';
    $final_key = resolve_variant_key($key, $size, $minio['endpoint'], $minio['bucket']);
    stream_from_minio("{$minio['endpoint']}/{$minio['bucket']}/{$final_key}");
    exit;
}

// ============================================================
// 3b. 不裁剪：尺寸变体 + 直出图片字节流（原逻辑）
// ============================================================
$size = strtolower(trim((string)($_GET['size'] ?? 'original')));
if (!in_array($size, ['original', 'md', 'th'], true)) {
    $size = 'original';
}
$final_key = resolve_variant_key($key, $size, $minio['endpoint'], $minio['bucket']);

stream_from_minio("{$minio['endpoint']}/{$minio['bucket']}/{$final_key}");
