<?php
/**
 * 共享图片库（被 image.php 与 wallpaper.php 共同 include）
 *
 * 目的：让「尺寸变体选择 + MinIO 流式代理」逻辑只存在一份，
 *       避免 image.php 与 wallpaper.php 两处实现漂移。
 *
 * 提供：
 *   minio_head($url)                                  → HEAD 请求拿状态码
 *   resolve_variant_key($key,$size,$endpoint,$bucket) → 解析最终对象 key（md/th 变体优先，缺失回退原图）
 *   stream_from_minio($url)                           → 流式输出图片到客户端（不缓冲整图）
 *
 * 缓存头（ETag / Cache-Control）由调用方决定，本库不代劳：
 *   image.php     → 不可变缓存（key+size 固定，内容永不变）
 *   wallpaper.php → no-store（同一 URL 每次返回不同图，绝不能缓存）
 */

declare(strict_types=1);

/**
 * 对 MinIO 对象发起 HEAD 请求，返回 HTTP 状态码（失败返回 0）
 */
function minio_head(string $url): int
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY         => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

/**
 * 解析最终对象 key
 *  - size=original → 原图
 *  - size=md/th    → 优先 chevereto 预生成的 .md./.th. 变体；变体不存在则回退原图
 *
 * 机械硬盘场景下，走 md/th 变体能把读取量与带宽降低 10~100 倍。
 */
function resolve_variant_key(string $key, string $size, string $endpoint, string $bucket): string
{
    if ($size === 'original') {
        return $key;
    }
    $dot = strrpos($key, '.');
    if ($dot === false) {
        return $key;
    }
    $base    = substr($key, 0, $dot);
    $ext     = substr($key, $dot + 1);
    $variant = $base . '.' . $size . '.' . $ext;

    if (minio_head("{$endpoint}/{$bucket}/{$variant}") === 200) {
        return $variant;
    }
    return $key; // 变体不存在 → 回退原图
}

/**
 * 从 MinIO 流式输出图片到客户端
 *
 *  - 边读边吐，不把整张图缓冲进 PHP 内存（对几 MB 的原图尤其重要）
 *  - 只负责 Content-Type / Content-Length + body，缓存头由调用方先行输出
 *
 * 注意：$content_type 必须按引用捕获，否则 WRITEFUNCTION 闭包拿到的是
 *       闭包创建时的快照（image/jpeg），PNG/WebP 会被错误标注。
 */
function stream_from_minio(string $url): void
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HEADER         => false,
        CURLOPT_HTTPHEADER     => [],
    ]);

    $content_type   = 'image/jpeg';
    $content_length = null;
    $started        = false;

    // 收集响应头：首段 body 到达前把 Content-Type / Content-Length 补发出去
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $h) use (&$content_type, &$content_length) {
        $len  = strlen($h);
        $line = trim($h);
        if ($line === '') return $len;
        $low = strtolower($line);
        if (str_starts_with($low, 'content-type:')) {
            $content_type = trim(substr($line, 13));
        } elseif (str_starts_with($low, 'content-length:')) {
            $content_length = (int)trim(substr($line, 15));
        }
        return $len;
    });

    // 流式响应体：首个分片到达时才输出头，保证 Content-Type 已被上面的回调更新
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $data) use (&$started, &$content_type, &$content_length) {
        if (!$started) {
            header("Content-Type: {$content_type}");
            if ($content_length !== null) {
                header("Content-Length: {$content_length}");
            }
            $started = true;
        }
        echo $data;
        return strlen($data);
    });

    $ok        = curl_exec($ch);
    $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno     = curl_errno($ch);
    $err       = curl_error($ch);
    curl_close($ch);

    // 网络层错误
    if ($errno !== 0 || $ok === false) {
        if (!$started) { // 头还没发出去，才能改状态码
            http_response_code(502);
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode([
                'error'   => true,
                'message' => "MinIO 请求失败: {$err}",
                'data'    => null,
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    // HTTP 层错误
    if ($http_code !== 200) {
        if (!$started) {
            $msg = match ($http_code) {
                404 => '壁纸不存在',
                403 => '无权限访问',
                500 => 'MinIO 内部错误',
                default => "HTTP {$http_code}",
            };
            http_response_code($http_code);
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode([
                'error'   => true,
                'message' => $msg,
                'data'    => null,
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
}

/**
 * 从 MinIO 拉取对象原始字节（用于需要二次处理的场景，如裁剪去黑边）
 * 失败 / 非 200 返回 null
 */
function fetch_minio_bytes(string $url): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HEADER         => false,
    ]);
    $body  = curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    curl_close($ch);
    if ($errno !== 0 || $body === false || $code !== 200) {
        return null;
    }
    return $body;
}

/**
 * 服务端裁剪缓存：同一 (key, ratio, max) 10 分钟内复用，避免重复解码大图。
 * 缓存对客户端不可见（响应仍带 no-store），只是省去重复 GD 计算。
 */
function wallpaper_crop_cache_path(string $key, float $ratio, int $maxSide): string
{
    $cacheDir = '/data/chevereto/www/cache';
    if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
        $cacheDir = sys_get_temp_dir();
    }
    $hash = md5($key . '|' . $ratio . '|' . $maxSide);
    return rtrim($cacheDir, '/') . '/wp_crop_' . $hash . '.bin';
}

/**
 * 将图片二进制按「目标宽高比」做 cover（等比覆盖裁剪）：
 *   原图更宽 → 裁掉左右；原图更高 → 裁掉上下。
 * 输出恰好填满目标比例，壁纸引擎不再因比例不符而加黑边。
 * 同时按 maxSide 限制最长边（只在超出时缩小，不放大）。
 *
 * 返回 ['type' => mime, 'data' => bytes]；不支持的格式返回 null（调用方应回退直出原图）。
 */
function cover_crop_to_ratio(string $bin, float $ratio, int $maxSide): ?array
{
    $info = @getimagesizefromstring($bin);
    if (!$info || empty($info['mime'])) {
        return null;
    }
    $srcW = $info[0];
    $srcH = $info[1];
    $mime = $info['mime'];

    $src = @imagecreatefromstring($bin);
    if ($src === false) {
        return null;
    }

    $srcRatio = $srcW / (float)$srcH;
    if ($srcRatio >= $ratio) {
        // 原图更宽：保留高度，裁掉左右
        $cropH = $srcH;
        $cropW = (int)round($srcH * $ratio);
        $cropX = (int)round(($srcW - $cropW) / 2);
        $cropY = 0;
    } else {
        // 原图更高：保留宽度，裁掉上下
        $cropW = $srcW;
        $cropH = (int)round($srcW / $ratio);
        $cropX = 0;
        $cropY = (int)round(($srcH - $cropH) / 2);
    }

    // 目标尺寸：先裁到目标比例，再按 maxSide 限制最长边（不放大）
    $dstW = $cropW;
    $dstH = $cropH;
    $longest = max($dstW, $dstH);
    if ($longest > $maxSide) {
        $scale = $maxSide / (float)$longest;
        $dstW = (int)round($dstW * $scale);
        $dstH = (int)round($dstH * $scale);
    }

    $out = imagecreatetruecolor($dstW, $dstH);
    if ($mime === 'image/png' || $mime === 'image/webp') {
        // 保留透明通道，避免透明区被填成黑色
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $trans = imagecolorallocatealpha($out, 0, 0, 0, 127);
        imagefilledrectangle($out, 0, 0, $dstW, $dstH, $trans);
    } else {
        $white = imagecolorallocate($out, 255, 255, 255);
        imagefilledrectangle($out, 0, 0, $dstW, $dstH, $white);
    }
    imagecopyresampled($out, $src, 0, 0, $cropX, $cropY, $dstW, $dstH, $cropW, $cropH);

    ob_start();
    if ($mime === 'image/png' || $mime === 'image/webp') {
        imagepng($out);
        $type = 'image/png';
    } else {
        imagejpeg($out, null, 88);
        $type = 'image/jpeg';
    }
    $data = ob_get_clean();
    imagedestroy($src);
    imagedestroy($out);

    if ($data === false || $data === '') {
        return null;
    }
    return ['type' => $type, 'data' => $data];
}
