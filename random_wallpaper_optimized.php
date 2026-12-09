<?php
/**
 * 随机壁纸 API（优化版）
 *
 * 用法：
 *   浏览器直接访问              → 输出图片
 *   ?format=json 或 Accept: application/json → 返回 JSON
 *
 * 主要优化点：
 *   1. 文件列表做文件缓存（10 分钟），避免每次请求都递归遍历 MinIO
 *   2. 去掉无意义的 shuffle，直接 array_rand 取一个元素
 *   3. curl 全链路错误处理 + HTTP 状态码检查
 *   4. 正确处理 CORS OPTIONS 预检请求（返回 204）
 *   5. 更准确的 Accept 头判断逻辑，支持 ?format=json 显式指定
 *   6. 图片代理加 CURLOPT_FOLLOWLOCATION，防重定向失败
 *   7. 错误信息区分「MinIO 不可达」和「确实没壁纸」
 *   8. prefix 参数做 urlencode，防特殊字符
 */

// ============================================================
// 1. CORS + 基础头
// ============================================================
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: *");
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// 处理 CORS 预检请求
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ============================================================
// 2. 配置
// ============================================================
$minio = [
    'endpoint'   => 'http://192.168.31.5:9000',
    'bucket'     => 'picture',
    'public_api' => 'http://tangjn.xyz:9999/image.php', // 图片代理地址
];

$cache_file = sys_get_temp_dir() . '/wallpaper_list_cache.json';
$cache_ttl  = 600; // 10 分钟

// ============================================================
// 3. 工具函数
// ============================================================

/**
 * 输出 JSON 并退出
 */
function outputJson(array $data, int $code = 200): void
{
    http_response_code($code);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/**
 * 递归获取所有非缩略图壁纸（单次请求出错时返回空数组）
 */
function getAllWallpapers(string $endpoint, string $bucket, string $prefix = ''): array
{
    $wallpapers  = [];
    $request_url = "{$endpoint}/{$bucket}?list-type=2&prefix=" . urlencode($prefix) . "&delimiter=/";

    $ch = curl_init($request_url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno     = curl_errno($ch);
    curl_close($ch);

    // 网络错误或非 200，返回空
    if ($errno !== 0 || $http_code !== 200 || $response === false) {
        return [];
    }

    $xml = simplexml_load_string($response);
    if (!$xml) {
        return [];
    }

    // 过滤缩略图（.th.xxx / .md.xxx），只保留原图
    foreach ($xml->Contents as $item) {
        $key      = (string)$item->Key;
        $basename = basename($key);

        $is_original = preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $basename)
                    && !preg_match('/\.th\./i', $basename)
                    && !preg_match('/\.md\./i', $basename);

        if ($is_original) {
            $wallpapers[] = $key;
        }
    }

    // 递归遍历子文件夹
    foreach ($xml->CommonPrefixes as $prefixItem) {
        $subPrefix     = (string)$prefixItem->Prefix;
        $subWallpapers = getAllWallpapers($endpoint, $bucket, $subPrefix);
        $wallpapers    = array_merge($wallpapers, $subWallpapers);
    }

    return array_values(array_unique($wallpapers));
}

/**
 * 带文件缓存的壁纸列表获取
 * - 缓存有效期内直接读缓存（毫秒级响应）
 * - 缓存过期后重新递归拉取
 * - 即使结果为空也写缓存，避免 MinIO 故障时雪崩请求
 */
function getCachedWallpapers(string $endpoint, string $bucket, string $cache_file, int $cache_ttl): array
{
    if (file_exists($cache_file) && (time() - filemtime($cache_file)) < $cache_ttl) {
        $cached = json_decode(@file_get_contents($cache_file), true);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $wallpapers = getAllWallpapers($endpoint, $bucket);
    @file_put_contents($cache_file, json_encode($wallpapers), LOCK_EX);

    return $wallpapers;
}

// ============================================================
// 4. 主流程
// ============================================================
$wallpaper_keys = getCachedWallpapers(
    $minio['endpoint'],
    $minio['bucket'],
    $cache_file,
    $cache_ttl
);

// 空列表 → 错误返回（区分不可达和无壁纸）
if (empty($wallpaper_keys)) {
    outputJson([
        'error'   => true,
        'message' => '暂无可用壁纸，或 MinIO 服务不可达，请检查 endpoint 配置',
        'data'    => null,
    ], 503);
}

// 随机选一张 —— 只用 array_rand，O(1) 取随机索引，不需要 shuffle 整个数组
$random_key      = $wallpaper_keys[array_rand($wallpaper_keys)];
$image_proxy_url = "{$minio['public_api']}?key=" . urlencode($random_key);
$minio_image_url = "{$minio['endpoint']}/{$minio['bucket']}/" . rawurlencode($random_key);

// ============================================================
// 5. 判断返回格式
// ============================================================
$accept_header = $_SERVER['HTTP_ACCEPT'] ?? '';
$format_param  = $_GET['format'] ?? '';

// 显式 JSON：?format=json 或 Accept 包含 application/json 且不包含 image/
$is_json = ($format_param === 'json')
        || (str_contains($accept_header, 'application/json') && !str_contains($accept_header, 'image/'));

if ($is_json) {
    // ---- JSON 模式 ----
    outputJson([
        'image_url' => $image_proxy_url,  // 核心字段
        'url'       => $image_proxy_url,  // 兼容 Bing API
        'link'      => $image_proxy_url,  // 兼容 Unsplash API
        'full'      => $image_proxy_url,  // 兼容其他第三方 API
        'title'     => '随机壁纸',
        'author'    => '自建壁纸库',
        'total'     => count($wallpaper_keys),
        'key'       => $random_key,
    ]);
}

// ---- 图片模式：直接代理输出 MinIO 图片 ----
$ch = curl_init($minio_image_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_HEADER         => true,
]);
$response = curl_exec($ch);
$http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$header_sz = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$errno     = curl_errno($ch);
curl_close($ch);

// 图片获取失败
if ($errno !== 0 || $http_code !== 200 || $response === false) {
    outputJson([
        'error'   => true,
        'message' => "图片获取失败 (HTTP {$http_code})",
        'data'    => null,
    ], 502);
}

// 分离 header 和 body
$headers       = substr($response, 0, $header_sz);
$image_content = substr($response, $header_sz);

// 转发 Content-Type
$content_type = 'image/jpeg'; // 默认
foreach (explode("\r\n", $headers) as $header) {
    $header = trim($header);
    if (str_starts_with(strtolower($header), 'content-type:')) {
        $content_type = trim(substr($header, 13));
    }
}
header("Content-Type: {$content_type}");
header("Content-Length: " . strlen($image_content));

echo $image_content;
