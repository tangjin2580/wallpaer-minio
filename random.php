<?php
/**
 * 随机壁纸 API（优化版 v2）
 *
 * 用法：
 *   浏览器直接访问              → 输出图片（横竖屏自适应）
 *   ?format=json               → 返回 JSON
 *   ?orientation=landscape     → 仅横屏
 *   ?orientation=portrait      → 仅竖屏
 *   ?orientation=auto          → 根据 User-Agent 自动判断（默认行为）
 *   不加 orientation 参数        → 完全随机，不限方向
 *   ?mode=minio                 → 图源直接读 MinIO（默认）
 *   ?mode=chevereto             → 图源取自 chevereto 图库（自带准确宽高，横竖屏筛选更精准）
 *   ?mode=chevereto&album=22    → 仅从指定相册随机（支持相册 ID 或名称，如 album=二次元电脑壁纸）
 *   ?mode=chevereto&action=albums → 返回可用相册清单（id / 名称 / 图片数）
 *   说明：album 可与 orientation 组合，例如只取某相册里的横屏图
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
    // 实际值在下方按当前访问协议/域名动态覆盖，这里只作兜底
    'public_api' => 'https://tangjn.cn/image.php',
];

// 对外图片代理地址：跟随当前访问的协议与域名（局域网 LAN IP、公网域名都正常）。
// 反代后端只看到 HTTP，优先用 X-Forwarded-Proto；没传时按「无端口公网域名」兜底判 HTTPS，
// 避免 HTTPS 页面拿到 http://域名:9999 后被浏览器自动升级成 https://域名:9999 而握手失败。
$fwd_proto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
if ($fwd_proto !== '') {
    $pub_scheme = strtolower(trim(explode(',', $fwd_proto)[0]));
} else {
    $pub_scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
}
$pub_host = $_SERVER['HTTP_HOST'] ?? 'tangjn.cn';
if ($pub_scheme === 'http'
    && strpos($pub_host, ':') === false
    && strtolower($pub_host) !== 'localhost'
    && !preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $pub_host)) {
    $pub_scheme = 'https';
}
$minio['public_api'] = $pub_scheme . '://' . $pub_host . '/image.php';

$cache_file        = __DIR__ . '/cache/wallpaper_list_cache.json';
$orient_cache_file = __DIR__ . '/cache/wallpaper_orient_cache.json';
$cache_ttl         = 600;   // 壁纸列表缓存 10 分钟
$orient_cache_ttl  = 86400; // 尺寸缓存 24 小时

// ============================================================
// 3. 工具函数
// ============================================================

function outputJson(array $data, int $code = 200): void
{
    http_response_code($code);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/**
 * 从图片头部字节解析宽高（支持 JPEG / PNG / WebP / GIF）
 * 只需下载前 64KB，不下载整张图
 */
function parseImageDimensions(string $data): ?array
{
    $len = strlen($data);
    if ($len < 8) return null;

    // --- PNG ---
    if ($len >= 24 && ord($data[0]) === 0x89 && substr($data, 1, 3) === 'PNG') {
        $w = unpack('N', substr($data, 16, 4))[1];
        $h = unpack('N', substr($data, 20, 4))[1];
        return ['w' => $w, 'h' => $h];
    }

    // --- JPEG ---
    if ($len >= 4 && $data[0] === "\xFF" && $data[1] === "\xD8") {
        $pos = 2;
        while ($pos < $len - 9) {
            if ($data[$pos] !== "\xFF") { $pos++; continue; }
            $marker = ord($data[$pos + 1]);
            // SOF0 (0xC0), SOF1 (0xC1), SOF2 (0xC2)
            if ($marker >= 0xC0 && $marker <= 0xC2) {
                $h = unpack('n', substr($data, $pos + 5, 2))[1];
                $w = unpack('n', substr($data, $pos + 7, 2))[1];
                return ['w' => $w, 'h' => $h];
            }
            if ($marker === 0xD9) break; // EOI, stop
            $seg_len = unpack('n', substr($data, $pos + 2, 2))[1];
            $pos += 2 + $seg_len;
        }
        return null; // SOF not in header range
    }

    // --- WebP ---
    if ($len >= 30 && substr($data, 0, 4) === 'RIFF' && substr($data, 8, 4) === 'WEBP') {
        $fmt = substr($data, 12, 4);
        if ($fmt === 'VP8 ') {
            // Lossy: width/height at offset 26/28 (14 bits each)
            $w = unpack('v', substr($data, 26, 2))[1] & 0x3FFF;
            $h = unpack('v', substr($data, 28, 2))[1] & 0x3FFF;
            return ['w' => $w, 'h' => $h];
        }
        if ($fmt === 'VP8L') {
            // Lossless: 14-bit width + 14-bit height in a single 32-bit word at offset 21
            $bits = unpack('V', substr($data, 21, 4))[1];
            return ['w' => ($bits & 0x3FFF) + 1, 'h' => (($bits >> 14) & 0x3FFF) + 1];
        }
        if ($fmt === 'VP8X') {
            // Extended: 24-bit width-1 at offset 20, 24-bit height-1 at offset 23
            $w = unpack('V', substr($data, 20, 3) . "\x00")[1] + 1;
            $h = unpack('V', substr($data, 23, 3) . "\x00")[1] + 1;
            return ['w' => $w, 'h' => $h];
        }
        return null;
    }

    // --- GIF ---
    if ($len >= 10 && substr($data, 0, 4) === 'GIF8') {
        $w = unpack('v', substr($data, 6, 2))[1];
        $h = unpack('v', substr($data, 8, 2))[1];
        return ['w' => $w, 'h' => $h];
    }

    return null;
}

/**
 * 从 MinIO 下载图片头部（前 64KB）并解析尺寸
 * 返回 ['w' => int, 'h' => int] 或 null
 */
function fetchImageDimensions(string $endpoint, string $bucket, string $key): ?array
{
    $url = "{$endpoint}/{$bucket}/" . rawurlencode($key);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
        // Range 请求，只下载前 64KB（足够覆盖绝大多数图片头部）
        CURLOPT_HTTPHEADER     => ['Range: bytes=0-65535'],
    ]);
    $data      = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno     = curl_errno($ch);
    curl_close($ch);

    // 必须是 206 Partial Content
    if ($errno !== 0 || $http_code !== 206 || empty($data)) {
        return null;
    }

    return parseImageDimensions($data);
}

/**
 * 加载尺寸缓存（带 TTL 过期检查）
 */
function loadOrientCache(string $file, int $ttl): array
{
    if (file_exists($file) && (time() - filemtime($file)) < $ttl) {
        $data = json_decode(@file_get_contents($file), true);
        if (is_array($data)) return $data;
    }
    return [];
}

/**
 * 保存尺寸缓存
 */
function saveOrientCache(string $file, array $cache): void
{
    @file_put_contents($file, json_encode($cache), LOCK_EX);
}

/**
 * 拉取 MinIO 列表的「单页」结果（S3 ListObjects v2）
 * 返回 NextContinuationToken（未截断则返回空字符串）
 * $contents / $prefixes 通过引用累加
 */
function listBucketPage(
    string $endpoint,
    string $bucket,
    string $prefix,
    string $token,
    array  &$contents,
    array  &$prefixes
): string {
    $url = "{$endpoint}/{$bucket}?list-type=2&prefix=" . urlencode($prefix) . "&delimiter=/";
    if ($token !== '') {
        $url .= "&continuation-token=" . urlencode($token);
    }

    $ch = curl_init($url);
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

    if ($errno !== 0 || $http_code !== 200 || $response === false) {
        return '';
    }
    $xml = simplexml_load_string($response);
    if (!$xml) return '';

    foreach ($xml->Contents as $item) {
        $contents[] = (string)$item->Key;
    }
    foreach ($xml->CommonPrefixes as $p) {
        $prefixes[] = (string)$p->Prefix;
    }
    return (string)($xml->NextContinuationToken ?? '');
}

/**
 * 递归获取所有非缩略图壁纸（完整处理分页，不再遗漏）
 */
function getAllWallpapers(string $endpoint, string $bucket, string $prefix = ''): array
{
    $wallpapers = [];
    $queue      = [$prefix];

    while (!empty($queue)) {
        $cur   = (string)array_shift($queue);
        $token = '';
        do {
            $contents = [];
            $prefixes = [];
            $token    = listBucketPage($endpoint, $bucket, $cur, $token, $contents, $prefixes);

            foreach ($contents as $key) {
                $basename = basename($key);
                $is_original = preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $basename)
                            && !preg_match('/\.th\./i', $basename)
                            && !preg_match('/\.md\./i', $basename);
                if ($is_original) {
                    $wallpapers[] = $key;
                }
            }
            foreach ($prefixes as $p) {
                $queue[] = $p;
            }
        } while ($token !== '');
    }

    return array_values(array_unique($wallpapers));
}

/**
 * 带文件缓存的壁纸列表获取
 */
function getCachedWallpapers(string $endpoint, string $bucket, string $cache_file, int $cache_ttl): array
{
    if (file_exists($cache_file) && (time() - filemtime($cache_file)) < $cache_ttl) {
        $cached = json_decode(@file_get_contents($cache_file), true);
        if (is_array($cached)) return $cached;
    }

    $wallpapers = getAllWallpapers($endpoint, $bucket);
    @file_put_contents($cache_file, json_encode($wallpapers), LOCK_EX);

    return $wallpapers;
}

/**
 * User-Agent 检测：手机/平板 → portrait，其他 → landscape
 */
function detectOrientationFromUA(): string
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    // 常见移动设备标识
    $is_mobile = (bool)preg_match(
        '/Mobile|Android(?!.*Tablet)|iPhone|iPod|webOS|BlackBerry|Windows Phone|Opera Mini|IEMobile/i',
        $ua
    );
    return $is_mobile ? 'portrait' : 'landscape';
}

/**
 * 按方向筛选随机壁纸
 * - 先从已知尺寸的 key 中匹配（O(1) 缓存命中）
 * - 匹配不到再逐个拉取未知 key 的尺寸（每次最多 20 次下载）
 * - 全部失败则降级为完全随机
 */
function selectByOrientation(
    array $keys,
    string $orientation,
    array &$orientCache,
    string $endpoint,
    string $bucket
): string {
    // 完全随机 → 最快的路径
    if ($orientation === 'any') {
        return $keys[array_rand($keys)];
    }

    $is_landscape_target = ($orientation === 'landscape');
    $shuffled  = $keys;
    shuffle($shuffled);

    $fetches    = 0;
    $max_fetches = 20; // 每次请求最多拉取 20 张新壁纸的尺寸

    foreach ($shuffled as $key) {
        // 先从缓存取尺寸
        $dims = $orientCache[$key] ?? null;

        // 缓存未命中 → 拉取尺寸
        if ($dims === null) {
            if ($fetches >= $max_fetches) continue; // 超过上限，跳过
            $dims = fetchImageDimensions($endpoint, $bucket, $key);
            if ($dims !== null) {
                $orientCache[$key] = $dims;
                $fetches++;
            } else {
                // 无法解析（如 SVG 等），标记为 0x0 跳过
                $orientCache[$key] = ['w' => 0, 'h' => 0];
                continue;
            }
        }

        if ($dims['w'] === 0 && $dims['h'] === 0) continue; // 无法解析的图

        $is_landscape = $dims['w'] > $dims['h'];
        $is_portrait  = $dims['h'] > $dims['w'];

        if ($is_landscape && $is_landscape_target) return $key;
        if ($is_portrait && !$is_landscape_target) return $key;
    }

    // 没找到匹配 → 返回随机一张
    return $keys[array_rand($keys)];
}

/**
 * 从 chevereto 同步生成的 JSON 列表加载图库
 * chevereto 的存储后端即 MinIO（picture bucket），这里只取"目录 + 准确宽高 + 所属相册"
 * 返回 ['images'=>[['key','w','h','album_id','album_name']], 'albums'=>[id=>['name','count']], ...]
 */
function getCheveretoData(string $file): array
{
    if (!file_exists($file)) {
        return ['images' => [], 'albums' => [], 'updated' => 0, 'count' => 0];
    }
    $data = json_decode(@file_get_contents($file), true);
    if (!is_array($data)) {
        return ['images' => [], 'albums' => [], 'updated' => 0, 'count' => 0];
    }
    $images = [];
    foreach (($data['images'] ?? []) as $img) {
        $key = (string)($img['key'] ?? '');
        if ($key === '') continue;
        $images[] = [
            'key'        => $key,
            'w'          => (int)($img['width'] ?? 0),
            'h'          => (int)($img['height'] ?? 0),
            'album_id'   => isset($img['album_id']) ? (int)$img['album_id'] : null,
            'album_name' => (string)($img['album_name'] ?? ''),
        ];
    }
    $albums = [];
    foreach (($data['albums'] ?? []) as $aid => $ainfo) {
        $aid_i = (int)$aid;
        if (is_array($ainfo)) {
            $albums[$aid_i] = [
                'name'  => (string)($ainfo['name'] ?? ''),
                'count' => (int)($ainfo['count'] ?? 0),
            ];
        } else {
            $albums[$aid_i] = ['name' => (string)$ainfo, 'count' => 0];
        }
    }
    return [
        'images'  => $images,
        'albums'  => $albums,
        'updated' => (int)($data['updated'] ?? 0),
        'count'   => count($images),
    ];
}

/**
 * 解析 album 参数 → 相册 ID
 *  - 纯数字 → 当作相册 ID 直接匹配
 *  - 其它（含中文名称）→ 与相册名称做大小写不敏感匹配
 * 匹配不到返回 null
 */
function resolveAlbumId(string $album_param, array $albums): ?int
{
    if (is_numeric($album_param)) {
        $id = (int)$album_param;
        return isset($albums[$id]) ? $id : null;
    }
    $want = mb_strtolower($album_param, 'UTF-8');
    foreach ($albums as $id => $a) {
        if (mb_strtolower((string)($a['name'] ?? ''), 'UTF-8') === $want) {
            return (int)$id;
        }
    }
    return null;
}

/**
 * 统一随机选取（minio / chevereto 通用）
 * $img_list: [['key','w','h']]
 *  - chevereto 模式：w/h 已知，直接判断方向，无需下载字节
 *  - minio 模式：w/h 为 0，运行时按需拉取头部字节解析（复用 $orientCache）
 */
function selectRandom(array $img_list, string $orientation, string $endpoint, string $bucket, array &$orientCache): string
{
    if (empty($img_list)) return '';

    // 完全随机 → 最快路径
    if ($orientation === 'any') {
        return $img_list[array_rand($img_list)]['key'];
    }

    $want_landscape = ($orientation === 'landscape');
    $shuffled = $img_list;
    shuffle($shuffled);

    $matches  = [];    // 已知方向匹配的 key 集合
    $fetches  = 0;
    $max_fetches = 80; // 每次请求最多拉取未知尺寸的图片头部（用于不在 chevereto 索引里的图）

    foreach ($shuffled as $item) {
        $key = $item['key'];
        $w   = (int)$item['w'];
        $h   = (int)$item['h'];

        if ($w > 0 && $h > 0) {
            // 宽高已知（chevereto 索引或已缓存）：直接判定，绝不返回方向相反的图
            $ok = $want_landscape ? ($w > $h) : ($h > $w);
            if ($ok) $matches[] = $key;
            continue;
        }

        // 宽高未知（minio 模式下不在 chevereto 索引里的图）：按需拉取头部字节解析
        if ($fetches >= $max_fetches) continue;
        $dims = $orientCache[$key] ?? null;
        if ($dims === null) {
            $dims = fetchImageDimensions($endpoint, $bucket, $key);
            if ($dims !== null) {
                $orientCache[$key] = $dims;
            } else {
                $orientCache[$key] = ['w' => 0, 'h' => 0];
                continue;
            }
        }
        $fetches++;
        if ((int)$dims['w'] === 0 && (int)$dims['h'] === 0) continue;
        $ok = $want_landscape
            ? ((int)$dims['w'] > (int)$dims['h'])
            : ((int)$dims['h'] > (int)$dims['w']);
        if ($ok) $matches[] = $key;
    }

    // 只从「已知方向正确」的图里随机抽一张
    if (!empty($matches)) {
        return $matches[array_rand($matches)];
    }

    // 没有任何符合该方向的图：返回空串，由调用方给出明确错误，
    // 绝不退回「方向相反」的图（否则会误导用户「横竖屏没分辨好」）
    return '';
}

// ============================================================
// 4. 解析请求参数
// ============================================================
$accept_header = $_SERVER['HTTP_ACCEPT'] ?? '';
$format_param  = $_GET['format'] ?? '';
$orient_param  = $_GET['orientation'] ?? null;
$action_param  = strtolower(trim((string)($_GET['action'] ?? '')));
$album_param   = trim((string)($_GET['album'] ?? ''));
$size_param    = strtolower(trim((string)($_GET['size'] ?? 'original')));
if (!in_array($size_param, ['original', 'md', 'th'], true)) {
    $size_param = 'original';
}

// 方向参数处理
//   ?orientation=landscape → 只返回横屏
//   ?orientation=portrait  → 只返回竖屏
//   ?orientation=auto 或无 orientation 参数 → UA 自动检测
//   显式指定 format=json 或不传别的 → 不加 orientation 时不筛选（完全随机）
$orientation = null;
if ($orient_param === 'landscape') {
    $orientation = 'landscape';
} elseif ($orient_param === 'portrait') {
    $orientation = 'portrait';
} elseif ($orient_param === 'auto') {
    $orientation = detectOrientationFromUA();
} else {
    // 没有 orientation 参数 → 不筛选，完全随机
    $orientation = 'any';
}

// 图源模式：minio（默认，直接读 MinIO bucket）| chevereto（用 chevereto 图库目录，自带准确宽高）
$mode = strtolower(trim($_GET['mode'] ?? 'minio'));
if (!in_array($mode, ['minio', 'chevereto'], true)) {
    $mode = 'minio';
}

// ============================================================
// 5. 获取壁纸列表（按模式分支）
// ============================================================
if ($mode === 'chevereto') {
    // chevereto 模式：图源来自 chevereto 图库目录（由同步脚本生成，含准确宽高 + 相册）
    $chevereto_list_file = __DIR__ . '/chevereto_cache/chevereto_list.json';
    $cv = getCheveretoData($chevereto_list_file);
    $chevereto_albums = $cv['albums'];

    // action=albums → 返回可用相册清单，便于客户端发现
    if ($action_param === 'albums') {
        // 相册清单由 cron 每 10 分钟同步，可安全缓存 5 分钟，减少重复计算/读取
        header("Cache-Control: public, max-age=300");
        $list = [];
        foreach ($chevereto_albums as $aid => $a) {
            $list[] = ['id' => $aid, 'name' => $a['name'], 'count' => $a['count']];
        }
        outputJson([
            'source'      => 'chevereto',
            'updated'     => $cv['updated'],
            'album_count' => count($list),
            'albums'      => $list,
        ]);
    }

    $img_list = $cv['images'];
    if (empty($img_list)) {
        outputJson([
            'error'   => true,
            'message' => 'chevereto 图库列表为空或同步失败，请检查 chevereto_cache/chevereto_list.json 与同步脚本',
            'data'    => null,
        ], 503);
    }

    // album 筛选：支持相册 ID 或名称
    $current_album_id   = null;
    $current_album_name = null;
    if ($album_param !== '') {
        $album_id = resolveAlbumId($album_param, $chevereto_albums);
        if ($album_id === null) {
            $names = [];
            foreach ($chevereto_albums as $aid => $a) {
                $names[] = $aid . ':' . $a['name'];
            }
            outputJson([
                'error'           => true,
                'message'         => '未找到相册「' . $album_param . '」，请用 ?action=albums 查看可用相册（支持相册 ID 或名称）',
                'available_albums' => $names,
            ], 400);
        }
        $filtered = array_filter($img_list, function ($it) use ($album_id) {
            return ($it['album_id'] ?? null) === $album_id;
        });
        $img_list = array_values($filtered);
        if (empty($img_list)) {
            outputJson([
                'error'    => true,
                'message'  => '该相册下暂无可用图片',
                'album_id' => $album_id,
            ], 404);
        }
        $current_album_id   = $album_id;
        $current_album_name = $chevereto_albums[$album_id]['name'] ?? null;
    }
} else {
    // minio 模式（默认）：图源来自 picture bucket（即 chevereto 的存储后端）
    // 优先用 chevereto 已同步的目录作为「完整且准确」的 key 清单 + 宽高，
    // 避免对 MinIO 做全量列表（深层前缀多图时极易超时/截断），横竖屏也即时精准。
    $chevereto_list_file = __DIR__ . '/chevereto_cache/chevereto_list.json';
    $cv_m = getCheveretoData($chevereto_list_file);
    if (!empty($cv_m['images'])) {
        $img_list = [];
        foreach ($cv_m['images'] as $it) {
            $img_list[] = [
                'key' => $it['key'],
                'w'   => (int)($it['width']  ?? 0),
                'h'   => (int)($it['height'] ?? 0),
            ];
        }
    } else {
        // chevereto 同步不可用时，退回实时列 bucket（带缓存），并运行时解析尺寸
        $wallpaper_keys = getCachedWallpapers(
            $minio['endpoint'],
            $minio['bucket'],
            $cache_file,
            $cache_ttl
        );
        if (empty($wallpaper_keys)) {
            outputJson([
                'error'   => true,
                'message' => '暂无可用壁纸，或 MinIO 服务不可达，请检查 endpoint 配置',
                'data'    => null,
            ], 503);
        }
        $img_list = [];
        foreach ($wallpaper_keys as $k) {
            $img_list[] = ['key' => $k, 'w' => 0, 'h' => 0];
        }
    }
}

// ============================================================
// 5.5 action=list → 分页列表（壁纸墙 / 翻页浏览用）
//     ?mode=chevereto&action=list&page=1&per_page=48
//     &album=4&orientation=landscape&sort=random&seed=7
//   与随机接口不同：这里一次返回「一组图」，带缩略图地址与宽高，
//   供前端做瀑布流 / 翻页；结果按 seed 稳定打乱，翻页不会重复或漏图。
// ============================================================
if ($action_param === 'list') {
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $per_page = (int)($_GET['per_page'] ?? 48);
    if ($per_page < 12)  $per_page = 12;
    if ($per_page > 120) $per_page = 120;
    $sort = strtolower(trim((string)($_GET['sort'] ?? 'random')));
    $seed = (int)($_GET['seed'] ?? 0);

    // 方向筛选（宽高已知的图直接判定；未知的图只在 orientation=any 时保留）
    $list = [];
    foreach ($img_list as $it) {
        $w = (int)($it['w'] ?? 0);
        $h = (int)($it['h'] ?? 0);
        if ($orientation === 'landscape' && $w > 0 && $h > 0 && $w <= $h) continue;
        if ($orientation === 'portrait'  && $w > 0 && $h > 0 && $h <= $w) continue;
        if ($orientation !== 'any' && ($w === 0 || $h === 0)) continue;
        $list[] = $it;
    }

    // 排序：默认按 seed 稳定打乱（不同刷新换个顺序，翻页保持不变）
    if ($sort === 'random') {
        if ($seed === 0) $seed = (int)date('Ymd');
        mt_srand($seed);
        for ($i = count($list) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            $tmp = $list[$i]; $list[$i] = $list[$j]; $list[$j] = $tmp;
        }
    } elseif ($sort === 'new' || $sort === 'name') {
        usort($list, function ($a, $b) use ($sort) {
            return $sort === 'name'
                ? strcmp((string)$a['key'], (string)$b['key'])
                : strcmp((string)$b['key'], (string)$a['key']);
        });
    } else {
        $sort = 'default'; // 保持 chevereto 索引原有顺序
    }

    $total  = count($list);
    $pages  = (int)ceil($total / $per_page);
    $offset = ($page - 1) * $per_page;
    $slice  = array_slice($list, $offset, $per_page);

    // 图片地址复用顶部算好的 public_api，保证列表/JSON/浏览页三处协议一致
    $img_base = $minio['public_api'] . '?key=';

    $items = [];
    foreach ($slice as $it) {
        $k = (string)$it['key'];
        $ek = rawurlencode($k);
        $items[] = [
            'key'        => $k,
            'name'       => basename($k),
            'w'          => (int)($it['w'] ?? 0),
            'h'          => (int)($it['h'] ?? 0),
            'album_id'   => isset($it['album_id']) ? (int)$it['album_id'] : null,
            'album_name' => (string)($it['album_name'] ?? ''),
            'thumb'      => $img_base . $ek . '&size=th',
            'md'         => $img_base . $ek . '&size=md',
            'full'       => $img_base . $ek . '&size=original',
        ];
    }

    // 列表在 2 分钟内可被浏览器缓存：翻页/切换模式时少一次来回
    header('Cache-Control: public, max-age=120');

    outputJson([
        'source'      => $mode,
        'updated'     => $cv['updated'] ?? ($cv_m['updated'] ?? 0),
        'album_id'    => $current_album_id,
        'album_name'  => $current_album_name,
        'album_count' => count($chevereto_albums ?? []),
        'orientation' => $orientation,
        'sort'        => $sort,
        'seed'        => $seed,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $per_page,
        'pages'       => $pages,
        'items'       => $items,
    ]);
}

// ============================================================
// 6. 按方向筛选（minio / chevereto 通用）
// ============================================================
$orientCache = [];
if ($orientation !== 'any' && $mode === 'minio') {
    // 仅 minio 模式需要本地尺寸缓存（chevereto 自带准确宽高）
    $orientCache = loadOrientCache($orient_cache_file, $orient_cache_ttl);
}

$random_key = selectRandom(
    $img_list,
    $orientation,
    $minio['endpoint'],
    $minio['bucket'],
    $orientCache
);

// 指定方向但范围内没有任何符合的图（如某相册全是横屏却要竖屏）→ 明确报错，
// 绝不返回方向相反的图
if ($random_key === '' && $orientation !== 'any') {
    $orient_label = ($orientation === 'landscape') ? '横屏' : '竖屏';
    $album_hint   = ($current_album_name !== null) ? '（相册：' . $current_album_name . '）' : '';
    outputJson([
        'error'       => true,
        'message'     => '当前范围下没有符合「' . $orient_label . '」的图片' . $album_hint,
        'source'      => $mode,
        'album_id'    => $current_album_id,
        'album_name'  => $current_album_name,
        'orientation' => $orientation,
        'total'       => count($img_list),
    ], 404);
}

// 尺寸缓存有更新就存盘（仅 minio 模式）
if ($orientation !== 'any' && $mode === 'minio') {
    saveOrientCache($orient_cache_file, $orientCache);
}

// ============================================================
// 7. 构造 URL
// ============================================================
$image_proxy_url = "{$minio['public_api']}?key=" . urlencode($random_key);
if ($size_param !== 'original') {
    $image_proxy_url .= '&size=' . urlencode($size_param);
}

// ============================================================
// 7.5 浏览器直接访问 → 渲染 HTML 浏览页（下载按钮 + 换一张）
//     内容协商：仅当 Accept 含 text/html（浏览器直接打开）时渲染；
//     <img src> / 壁纸工具（Accept 为 image/* 或 */*）仍走下方 302 原图，保持兼容。
//     显式 ?view=1 强制浏览页；?raw=1 / ?img=1 强制返回原图（兼容旧书签 / 工具）。
// ============================================================
$force_view = isset($_GET['view']) || isset($_GET['html']);
$force_raw  = isset($_GET['raw'])  || isset($_GET['img']);
$want_html  = !$force_raw
           && $format_param !== 'json'
           && ($force_view || str_contains($accept_header, 'text/html'));

if ($want_html) {
    $display_url  = "{$minio['public_api']}?key=" . urlencode($random_key) . "&size=md";
    $original_url = "{$minio['public_api']}?key=" . urlencode($random_key) . "&size=original";
    $base_name    = basename($random_key);
    $dl_name      = ($current_album_name !== null)
        ? (preg_replace('#[\\/:*?"<>|\s]+#u', '_', $current_album_name) . '_' . $base_name)
        : $base_name;

    $js_display  = json_encode($display_url, JSON_UNESCAPED_SLASHES);
    $js_original = json_encode($original_url, JSON_UNESCAPED_SLASHES);
    $js_dlname   = json_encode($dl_name, JSON_UNESCAPED_UNICODE);

    $page_title = '随机壁纸' . ($current_album_name ? ' · ' . $current_album_name : '');
    $meta_html  = '图源 ' . htmlspecialchars($mode, ENT_QUOTES)
                . ($current_album_name ? ' · ' . htmlspecialchars($current_album_name, ENT_QUOTES) : '')
                . ' · ' . htmlspecialchars($random_key, ENT_QUOTES)
                . ' · 预览为压缩图，点图片或「打开原图」看高清';

    header("Content-Type: text/html; charset=utf-8");
    echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$page_title}</title>
<script>try{var _t=localStorage.getItem('wp-theme-v1');if(!_t){_t=(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light';}document.documentElement.setAttribute('data-theme',_t==='light'?'light':'dark');}catch(e){document.documentElement.setAttribute('data-theme','light');}</script>
<style>
  :root{--ink:#2b2233;--bg:#fbf4ea;--paper:#fbf4ea;--paper-2:#faf6ee;--line:rgba(43,34,51,.14);--line-2:rgba(43,34,51,.24);--card:rgba(255,255,255,.66);--accent:#3d55cc;--accent-2:#9b7bd4;--muted:#6f6a62;--shadow:0 8px 30px rgba(43,34,51,.16);}
  html[data-theme="dark"]{--ink:#ece5da;--bg:#14111b;--paper:#14111b;--paper-2:#1a1622;--line:rgba(236,229,218,.16);--line-2:rgba(236,229,218,.28);--card:rgba(255,255,255,.055);--accent:#93a8ff;--accent-2:#c3a9f2;--muted:#a79e93;--shadow:0 8px 30px rgba(0,0,0,.45);}
  *{box-sizing:border-box;}
  html,body{margin:0;min-height:100%;}
  body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;background:var(--bg);color:var(--ink);min-height:100vh;display:flex;flex-direction:column;transition:background .35s ease,color .35s ease;}
  header{height:72px;padding:0 clamp(18px,4.5vw,64px);display:flex;align-items:center;gap:20px;flex-wrap:wrap;border-bottom:1px solid var(--line);background:var(--paper);position:sticky;top:0;z-index:10;}
  header h1{font-size:18px;margin:0;background:linear-gradient(90deg,var(--accent),var(--accent-2));-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;white-space:nowrap;}
  .spacer{flex:1;}
  .toolbar{display:flex;gap:8px;flex-wrap:wrap;}
  button{font:inherit;border:1px solid var(--line-2);background:var(--card);color:var(--ink);padding:8px 14px;border-radius:10px;cursor:pointer;transition:filter .18s,transform .18s;}
  button.primary{background:linear-gradient(135deg,var(--accent),var(--accent-2));color:#fff;border:none;font-weight:600;}
  button:hover{filter:brightness(1.08);transform:translateY(-1px);}
  main{flex:1;display:flex;align-items:center;justify-content:center;padding:20px;position:relative;}
  main img{max-width:100%;max-height:calc(100vh - 170px);border-radius:12px;box-shadow:var(--shadow);display:none;cursor:pointer;}
  .spinner{width:34px;height:34px;border:3px solid var(--line-2);border-top-color:var(--accent);border-radius:50%;animation:spin .8s linear infinite;position:absolute;}
  @keyframes spin{to{transform:rotate(360deg);}}
  footer{padding:10px 20px;color:var(--muted);font-size:13px;border-top:1px solid var(--line);text-align:center;word-break:break-all;background:var(--paper);}
  a{color:var(--accent);}
  /* Liquid Glass 胶囊导航（自包含，与三页统一） */
  :root{--lg-glass-bg:rgba(255,255,255,.34);--lg-glass-border:rgba(255,255,255,.7);--lg-glass-shadow:rgba(70,50,100,.10);--lg-highlight:rgba(255,255,255,.92);--lg-caustic:rgba(255,255,255,.3);--lg-reflect-start:rgba(255,255,255,.5);--lg-reflect-end:rgba(255,255,255,0);--lg-glare:rgba(255,255,255,.4);--lg-pill-bg:rgba(253,249,240,.96);--lg-pill-shadow:0 4px 12px rgba(0,0,0,.05),0 1px 2px rgba(0,0,0,.03),inset 0 0 0 1px rgba(255,255,255,.7);--lg-ink:rgba(43,34,51,.55);--lg-ink-active:rgba(43,34,51,.96);--lg-blob-1:#cfe0f5;--lg-blob-2:#e4d6f0;--lg-blob-3:#f6e3c8;--lg-blob-op:.28;}
  :root[data-theme="dark"],html[data-theme="dark"],body.dark{--lg-glass-bg:rgba(38,34,50,.5);--lg-glass-border:rgba(255,255,255,.16);--lg-glass-shadow:rgba(0,0,0,.8);--lg-highlight:rgba(255,255,255,.22);--lg-caustic:rgba(255,255,255,.06);--lg-reflect-start:rgba(255,255,255,.16);--lg-glare:rgba(255,255,255,.14);--lg-pill-bg:rgba(92,84,116,.8);--lg-pill-shadow:0 4px 12px rgba(0,0,0,.5),0 1px 2px rgba(0,0,0,.3),inset 0 1px 1px rgba(255,255,255,.18);--lg-ink:rgba(236,229,218,.58);--lg-ink-active:#fff;--lg-blob-op:.38;}
  .lg-nav{position:relative;display:flex;align-items:center;flex:none;padding:4px;border-radius:99px;background:var(--lg-glass-bg);backdrop-filter:blur(22px) saturate(150%);-webkit-backdrop-filter:blur(22px) saturate(150%);box-shadow:0 18px 40px -14px var(--lg-glass-shadow),0 6px 16px -8px var(--lg-glass-shadow),inset 0 1px 2px -1px var(--lg-highlight),inset 0 -1px 2px -1px var(--lg-caustic),inset 0 0 0 1px var(--lg-glass-border);transition:box-shadow .5s ease,background .5s ease;z-index:1;}
  .lg-blobs{position:absolute;inset:0;border-radius:99px;overflow:hidden;z-index:0;pointer-events:none;}
  .lg-blob{position:absolute;width:80px;height:80px;border-radius:50%;filter:blur(26px);opacity:var(--lg-blob-op);animation:lgfloat 18s infinite alternate ease-in-out;}
  .lg-blob.a{background:var(--lg-blob-1);top:-40px;left:-10px;}
  .lg-blob.b{background:var(--lg-blob-2);bottom:-50px;left:38%;animation-delay:-6s;}
  .lg-blob.c{background:var(--lg-blob-3);top:-40px;right:-10px;animation-delay:-12s;}
  @keyframes lgfloat{0%{transform:translate(0,0) scale(1)}50%{transform:translate(12px,8px) scale(1.15)}100%{transform:translate(-8px,6px) scale(.95)}}
  .lg-nav::before{content:'';position:absolute;top:1px;left:1px;right:1px;height:46%;border-radius:99px 99px 22px 22px/99px 99px 11px 11px;background:linear-gradient(180deg,var(--lg-reflect-start),var(--lg-reflect-end));pointer-events:none;z-index:5;}
  .lg-glare-box{position:absolute;inset:0;border-radius:99px;overflow:hidden;pointer-events:none;z-index:4;}
  .lg-glare{position:absolute;inset:0;opacity:0;transition:opacity .3s ease;background:radial-gradient(circle 70px at var(--x,50%) var(--y,50%),var(--lg-glare) 0%,transparent 100%);mix-blend-mode:overlay;}
  .lg-nav:hover .lg-glare{opacity:1;}
  .lg-items{position:relative;display:flex;align-items:center;gap:2px;z-index:3;}
  .lg-pill{position:absolute;top:0;left:0;height:100%;border-radius:99px;background:var(--lg-pill-bg);box-shadow:var(--lg-pill-shadow);transition:transform .5s cubic-bezier(.34,1.3,.64,1),width .5s cubic-bezier(.34,1.3,.64,1),background .5s ease,box-shadow .5s ease;z-index:1;pointer-events:none;}
  .lg-btn{position:relative;display:flex;align-items:center;z-index:2;height:40px;padding:0 17px;border:0;border-radius:99px;background:transparent;font:inherit;font-size:.84rem;font-weight:500;color:var(--lg-ink);text-decoration:none;white-space:nowrap;cursor:pointer;-webkit-tap-highlight-color:transparent;transition:color .25s ease;}
  .lg-btn .lg-content{display:flex;align-items:center;gap:7px;pointer-events:none;transition:transform .2s cubic-bezier(.32,.72,0,1);}
  .lg-btn .lg-content svg{width:17px;height:17px;}
  .lg-btn:active .lg-content{transform:scale(.9);}
  .lg-btn.on{color:var(--lg-ink-active);}
  .lg-btn:hover{text-decoration:none;color:var(--lg-ink-active);}
  .lg-nav svg{display:block;}
  @media(prefers-reduced-motion:reduce){.lg-blob{animation:none;}.lg-pill{transition:transform .01s,width .01s;}}
  @media(max-width:560px){.lg-nav{padding:3px;}.lg-btn{height:32px;padding:0 10px;font-size:.76rem;}.lg-items{gap:2px;overflow-x:auto;scrollbar-width:none;-webkit-overflow-scrolling:touch;max-width:56vw;}.lg-items::-webkit-scrollbar{display:none;}}
  /* tt 主题开关（与主页同款） */
  .tt{flex:none;position:relative;display:inline-block;width:48px;line-height:0;cursor:pointer;-webkit-tap-highlight-color:transparent;vertical-align:middle;}
  .tt-input{position:absolute;opacity:0;width:0;height:0;}
  .tt-svg{display:block;width:100%;height:auto;overflow:visible;}
  .tt-container,.tt-patches,.tt-stars,.tt-button,.tt-sun,.tt-moon,.tt-cloud{transition-property:all;transition-timing-function:cubic-bezier(.4,0,.2,1);transition-duration:.25s;}
  .tt-input:checked+.tt-svg .tt-container{fill:#4a4258;}
  .tt-input:checked+.tt-svg .tt-button{transform:translate(28px,2.333px);}
  .tt-sun{opacity:1;}
  .tt-input:checked+.tt-svg .tt-sun{opacity:0;}
  .tt-moon{opacity:0;}
  .tt-input:checked+.tt-svg .tt-moon{opacity:1;}
  .tt-cloud{opacity:1;}
  .tt-input:checked+.tt-svg .tt-cloud{opacity:0;}
  .tt-stars{opacity:0;}
  .tt-input:checked+.tt-svg .tt-stars{opacity:1;}
  .tt-input:focus-visible+.tt-svg{outline:2px solid var(--accent-2);outline-offset:6px;border-radius:999px;}
  @media(max-width:820px){.tt{width:40px;}}
</style>
</head>
<body>
<header>
  <h1>🎨 随机壁纸</h1>
  <span class="spacer"></span>
  <div class="toolbar">
    <button class="primary" id="reroll">🔄 换一张</button>
    <button id="openFull">↗ 打开原图</button>
    <button id="downloadBtn">⬇ 下载原图</button>
  </div>
  <div class="lg-nav" id="lgNav">
    <div class="lg-blobs"><i class="lg-blob a"></i><i class="lg-blob b"></i><i class="lg-blob c"></i></div>
    <div class="lg-glare-box"><div class="lg-glare" id="lgGlare"></div></div>
    <div class="lg-items" id="lgItems">
      <div class="lg-pill" id="lgPill"></div>
      <a class="lg-btn active" href="./">
        <span class="lg-content"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9.5 12 3l9 6.5"/><path d="M5 9.5V21h14V9.5"/><path d="M9.5 21v-6h5v6"/></svg><span>主页</span></span>
      </a>
      <a class="lg-btn" href="wall.php">
        <span class="lg-content"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg><span>壁纸墙</span></span>
      </a>
      <a class="lg-btn" href="api.html">
        <span class="lg-content"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg><span>API 示例</span></span>
      </a>
    </div>
  </div>
  <label class="tt" title="深色 / 浅色">
    <input class="tt-input" type="checkbox" id="themeToggle" role="switch" aria-label="深色模式">
    <svg class="tt-svg" viewBox="0 0 69.667 44" xmlns="http://www.w3.org/2000/svg">
      <g transform="translate(3.5 3.5)">
        <g transform="matrix(1, 0, 0, 1, -3.5, -3.5)">
          <rect class="tt-container" fill="#d9d2c4" transform="translate(3.5 3.5)" rx="17.5" height="35" width="60.667"></rect>
        </g>
        <g class="tt-button" transform="translate(2.333 2.333)">
          <g class="tt-sun">
            <g transform="matrix(1, 0, 0, 1, -5.83, -5.83)"><circle fill="#f0e3b8" transform="translate(5.83 5.83)" r="15.167" cy="15.167" cx="15.167"></circle></g>
            <g transform="matrix(1, 0, 0, 1, -5.83, -5.83)"><path fill="rgba(246,254,247,0.29)" transform="translate(9.33 9.33)" d="M11.667,0A11.667,11.667,0,1,1,0,11.667,11.667,11.667,0,0,1,11.667,0Z"></path></g>
            <circle fill="#fbf1cf" transform="translate(8.167 8.167)" r="7" cy="7" cx="7"></circle>
          </g>
          <g class="tt-moon">
            <g transform="matrix(1, 0, 0, 1, -31.5, -5.83)"><circle fill="#cce6ee" transform="translate(31.5 5.83)" r="15.167" cy="15.167" cx="15.167"></circle></g>
            <g class="tt-patches" fill="#a6cad0" transform="translate(-24.415 -1.009)">
              <circle transform="translate(43.009 4.496)" r="2" cy="2" cx="2"></circle><circle transform="translate(39.366 17.952)" r="2" cy="2" cx="2"></circle><circle transform="translate(33.016 8.044)" r="1" cy="1" cx="1"></circle>
              <circle transform="translate(51.081 18.888)" r="1" cy="1" cx="1"></circle><circle transform="translate(33.016 22.503)" r="1" cy="1" cx="1"></circle><circle transform="translate(50.081 10.53)" r="1.5" cy="1.5" cx="1.5"></circle>
            </g>
          </g>
        </g>
        <g transform="matrix(1, 0, 0, 1, -3.5, -3.5)"><path class="tt-cloud" fill="#fff" transform="translate(-3466.47 -160.94)" d="M3512.81,173.815a4.463,4.463,0,0,1,2.243.62.95.95,0,0,1,.72-1.281,4.852,4.852,0,0,1,2.623.519c.034.02-.5-1.968.281-2.716a2.117,2.117,0,0,1,2.829-.274,1.821,1.821,0,0,1,.854,1.858c.063.037,2.594-.049,3.285,1.273s-.865,2.544-.807,2.626a12.192,12.192,0,0,1,2.278.892c.553.448,1.106,1.992-1.62,2.927a7.742,7.742,0,0,1-3.762-.3c-1.28-.49-1.181-2.65-1.137-2.624s-1.417,2.2-2.623,2.2a4.172,4.172,0,0,1-2.394-1.206,3.825,3.825,0,0,1-2.771.774c-3.429-.46-2.333-3.267-2.2-3.55A3.721,3.721,0,0,1,3512.81,173.815Z"></path></g>
        <g class="tt-stars" fill="#def8ff" transform="translate(3.585 1.325)">
          <path transform="matrix(-1, 0.017, -0.017, -1, 24.231, 3.055)" d="M.774,0,.566.559,0,.539.458.933.25,1.492l.485-.361.458.394L1.024.953,1.509.592.943.572Z"></path>
          <path transform="matrix(-0.777, 0.629, -0.629, -0.777, 23.185, 12.358)" d="M1.341.529.836.472.736,0,.505.46,0,.4.4.729l-.231.46L.605.932l.4.326L.9.786Z"></path>
          <path transform="matrix(0.438, 0.899, -0.899, 0.438, 23.177, 29.735)" d="M.015,1.065.475.9l.285.365L.766.772l.46-.164L.745.494.751,0,.481.407,0,.293.285.658Z"></path>
          <path transform="translate(12.677 0.388) rotate(104)" d="M1.161,1.6,1.059,1,1.574.722.962.607.86,0,.613.572,0,.457.446.881.2,1.454l.516-.274Z"></path>
          <path transform="matrix(-0.07, 0.998, -0.998, -0.07, 11.066, 15.457)" d="M.873,1.648l.114-.62L1.579.945,1.03.62,1.144,0,.706.464.157.139.438.7,0,1.167l.592-.083Z"></path>
          <path transform="translate(8.326 28.061) rotate(11)" d="M.593,0,.638.724,0,.982l.7.211.045.724.36-.64.7.211L1.342.935,1.7.294,1.063.552Z"></path>
          <path transform="translate(5.012 5.962) rotate(172)" d="M.816,0,.5.455,0,.311.323.767l-.312.455.516-.215.323.456L.827.911,1.343.7.839.552Z"></path>
          <path transform="translate(2.218 14.616) rotate(169)" d="M1.261,0,.774.571.114.3.487.967,0,1.538.728,1.32l.372.662.047-.749.728-.218L1.215.749Z"></path>
        </g>
      </g>
    </svg>
  </label>
</header>
<main>
  <div class="spinner" id="spinner"></div>
  <img id="img" alt="随机壁纸">
</main>
<footer id="meta">{$meta_html}</footer>
<script>
(function(){
  var box=document.getElementById('themeToggle');
  function apply(t){document.documentElement.setAttribute('data-theme',t);if(box)box.checked=(t==='dark');}
  var t='light';
  try{t=localStorage.getItem('wp-theme-v1')||(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light');}catch(e){}
  apply(t==='light'?'light':'dark');
  if(box)box.addEventListener('change',function(){var next=box.checked?'dark':'light';apply(next);try{localStorage.setItem('wp-theme-v1',next);}catch(e){}window.dispatchEvent(new Event('wp-theme-change'));});
})();
(function(){
  var nav=document.getElementById('lgNav');if(!nav)return;
  var items=document.getElementById('lgItems'),pill=document.getElementById('lgPill'),glare=document.getElementById('lgGlare');
  var btns=[].slice.call(nav.querySelectorAll('.lg-btn'));
  var base=nav.querySelector('.lg-btn.active')||btns[0];var current=base;
  function place(btn,smooth){if(!btn)return;if(!smooth)pill.style.transition='none';pill.style.width=btn.offsetWidth+'px';pill.style.transform='translateX('+btn.offsetLeft+'px)';if(!smooth){void pill.offsetWidth;pill.style.transition='';}}
  function highlight(btn){btns.forEach(function(b){b.classList.toggle('on',b===btn);});current=btn;place(btn,true);}
  btns.forEach(function(b){b.addEventListener('mouseenter',function(){highlight(b);});b.addEventListener('focus',function(){highlight(b);});});
  nav.addEventListener('mouseleave',function(){highlight(base);});
  items.addEventListener('focusout',function(e){if(!items.contains(e.relatedTarget))highlight(base);});
  items.addEventListener('scroll',function(){place(current,false);},{passive:true});
  nav.addEventListener('mousemove',function(e){var r=nav.getBoundingClientRect();glare.style.setProperty('--x',(e.clientX-r.left)+'px');glare.style.setProperty('--y',(e.clientY-r.top)+'px');});
  function measure(){place(current,false);}
  highlight(base);requestAnimationFrame(measure);window.addEventListener('load',measure);window.addEventListener('resize',measure);
})();
// 原有功能
const DISPLAY = {$js_display};
const ORIGINAL = {$js_original};
const DLNAME = {$js_dlname};
const img = document.getElementById('img');
const spinner = document.getElementById('spinner');
img.onload = function(){ spinner.style.display='none'; img.style.display='block'; };
img.onerror = function(){ spinner.style.display='none'; document.getElementById('meta').textContent='图片加载失败'; };
img.src = DISPLAY;
function reroll(){
  const u = new URL(location.href);
  u.searchParams.set('_', Date.now());
  location.href = u.toString();
}
function download(){
  fetch(ORIGINAL, {cache:'force-cache'})
    .then(function(r){ if(!r.ok) throw new Error('HTTP '+r.status); return r.blob(); })
    .then(function(b){ const o=URL.createObjectURL(b); const a=document.createElement('a'); a.href=o; a.download=DLNAME; document.body.appendChild(a); a.click(); a.remove(); setTimeout(function(){URL.revokeObjectURL(o);},2000); })
    .catch(function(){ window.open(ORIGINAL,'_blank'); });
}
document.getElementById('reroll').onclick = reroll;
document.getElementById('openFull').onclick = function(){ window.open(ORIGINAL,'_blank'); };
document.getElementById('downloadBtn').onclick = download;
img.onclick = function(){ window.open(ORIGINAL,'_blank'); };
</script>
</body>
</html>
HTML;
    exit;
}

// ============================================================
// 8. 判断返回格式
// ============================================================
$is_json = ($format_param === 'json')
        || (str_contains($accept_header, 'application/json') && !str_contains($accept_header, 'image/'));

// 构建 key -> 尺寸 映射：chevereto 模式直接有宽高；minio 模式取本地缓存
$dims_map = [];
foreach ($img_list as $it) {
    if ((int)$it['w'] > 0) {
        $dims_map[$it['key']] = ['w' => (int)$it['w'], 'h' => (int)$it['h']];
    } elseif (isset($orientCache[$it['key']])) {
        $dims_map[$it['key']] = $orientCache[$it['key']];
    }
}

if ($is_json) {
    $dims = $dims_map[$random_key] ?? null;
    $title = '随机壁纸';
    if ($mode === 'chevereto' && $current_album_name !== null) {
        $title = $current_album_name;
    }
    outputJson([
        'image_url'   => $image_proxy_url,
        'url'         => $image_proxy_url,
        'link'        => $image_proxy_url,
        'full'        => $image_proxy_url,
        'title'       => $title,
        'author'      => '自建壁纸库',
        'source'      => $mode,
        'album_id'    => $current_album_id,
        'album_name'  => $current_album_name,
        'total'       => count($img_list),
        'key'         => $random_key,
        'orientation' => $orientation !== 'any' ? $orientation : null,
        'width'       => $dims['w'] ?? null,
        'height'      => $dims['h'] ?? null,
    ]);
}

// ============================================================
// 9. 图片模式
// ============================================================
// 直接让客户端重定向到 image.php，由它统一负责「尺寸变体 + 流式代理 + HTTP 缓存」。
// 这样随机出口与服务图片出口只维护一份高性能逻辑，且重定向本身不读 HDD。
$redirect_url = "{$minio['public_api']}?key=" . urlencode($random_key);
if ($size_param !== 'original') {
    $redirect_url .= '&size=' . urlencode($size_param);
}
header("Location: {$redirect_url}", true, 302);
exit;
