<?php
// 图片出口：尺寸变体选择 + 流式代理 + 不可变 HTTP 缓存
//
// 机械硬盘场景下，核心优化点：
//   1) 支持 size=md|th，优先返回 chevereto 预生成的中等/缩略图（同一 bucket 的 .md./.th. 对象），
//      把 HDD 读取量与传输带宽降低 10~100 倍；
//   2) 流式输出，不把整张图缓冲进 PHP 内存；
//   3) 对固定 key+size 的图片返回不可变缓存（ETag + 1 年 immutable），
//      重复访问命中浏览器/中间层缓存，不再读 HDD。
//
// 与 wallpaper.php 共用 lib_image.php：变体解析与流式逻辑只有一份。
// 本端点针对「固定 key」的图，内容永不变，因此走不可变长缓存；
// 随机壁纸出口请用 wallpaper.php（它每次返回不同图，必须 no-store）。

require_once __DIR__ . '/lib_image.php';

ob_implicit_flush(1);
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: *");

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$minio = [
    'endpoint' => 'http://192.168.31.5:9000',
    'bucket'   => 'picture',
];

$key = trim((string)($_GET['key'] ?? ''));
if ($key === '') {
    http_response_code(400);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode([
        'error'   => true,
        'message' => '缺少壁纸 key 参数',
        'data'    => null,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
$key = rawurldecode($key);

// ============================================================
// 按目标宽高比 cover 裁剪（去黑边）
//   用法：image.php?key=xxx&ar=16:9[&max=2560]
//   用于「把指定这张图设为桌面壁纸」时仍能按屏幕比例裁好。
//   key+ar+max 三者固定 → 结果不变，因此仍可走不可变缓存。
//   随机壁纸场景请直接用 wallpaper.php（它每次换图，必须 no-store）。
// ============================================================
$target_ratio = null;
if (!empty($_GET['ar'])) {
    $ar = (string)$_GET['ar'];
    if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*[:xX]\s*(\d+(?:\.\d+)?)\s*$/', $ar, $m)) {
        $a = (float)$m[1];
        $b = (float)$m[2];
        if ($a > 0 && $b > 0) {
            $target_ratio = $a / $b;
        }
    }
}

$max_side = 2560;
if (!empty($_GET['max'])) {
    $ms = (int)$_GET['max'];
    if ($ms >= 320 && $ms <= 7680) {
        $max_side = $ms;
    }
}

if ($target_ratio !== null) {
    // 4K/8K 原图解码要吃 100~200MB，默认 128M 会直接 500
    @ini_set('memory_limit', '512M');
    $dot  = strrpos($key, '.');
    $base = $dot !== false ? substr($key, 0, $dot) : $key;
    $ext  = $dot !== false ? substr($key, $dot + 1) : 'jpg';

    // 优先原图（保证裁剪画质），原图缺失则退化为 md 变体
    $bin = fetch_minio_bytes("{$minio['endpoint']}/{$minio['bucket']}/{$key}");
    if ($bin === null) {
        $bin = fetch_minio_bytes("{$minio['endpoint']}/{$minio['bucket']}/{$base}.md.{$ext}");
    }

    $etag = '"' . md5($key . '|' . $target_ratio . '|' . $max_side) . '"';
    header("ETag: {$etag}");
    header("Cache-Control: public, max-age=31536000, immutable");
    header("X-Image-Crop: " . sprintf("%.4f", $target_ratio));

    // 服务端裁剪缓存：避免同一张图反复 GD 解码（24 小时内复用）
    $cache_path = wallpaper_crop_cache_path($key, $target_ratio, $max_side);
    $out = (is_file($cache_path) && (time() - filemtime($cache_path) < 86400))
        ? @file_get_contents($cache_path)
        : null;

    if ($out === null || $out === false || $out === '') {
        $cropped = ($bin !== null) ? cover_crop_to_ratio($bin, $target_ratio, $max_side) : null;
        if ($cropped !== null) {
            $out = $cropped['data'];
            @file_put_contents($cache_path, $out);
        }
    }

    if ($out !== null && $out !== false && $out !== '') {
        $info  = @getimagesizefromstring($out);
        $ctype = $info['mime'] ?? 'image/jpeg';
        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            http_response_code(304);
            exit;
        }
        header("Content-Type: {$ctype}");
        header("Content-Length: " . strlen($out));
        echo $out;
        exit;
    }
    // 取不到图或裁剪失败 → 落到下方原图直出
}

// 尺寸变体：original(原图) | md(中等) | th(缩略图)
$size = strtolower(trim((string)($_GET['size'] ?? 'original')));
if (!in_array($size, ['original', 'md', 'th'], true)) {
    $size = 'original';
}

// 计算最终对象 key：优先变体，变体不存在则回退原图
$final_key = resolve_variant_key($key, $size, $minio['endpoint'], $minio['bucket']);

// 不可变缓存：图内容（key+size 固定）不会变，浏览器/中间层可长期缓存，避免重复读 HDD
$etag = '"' . md5($final_key) . '"';
header("ETag: {$etag}");
header("Cache-Control: public, max-age=31536000, immutable");
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    exit;
}

stream_from_minio("{$minio['endpoint']}/{$minio['bucket']}/{$final_key}");
