# random-wallpaper-api 服务端配置

容器 `richarvey/nginx-php-fpm` 的原生配置有几处默认值很吃亏，这里做了调整。
`apply.sh` 会把下面四个文件灌进容器并热加载，容器重建后跑一次即可恢复。

| 文件 | 作用 |
|---|---|
| `nginx.conf` | 开启 gzip（html/php/json/svg）、sendfile+tcp_nopush、keepalive 65s、open_file_cache |
| `default.conf` | 图片 30 天 immutable 缓存、HTML 协商缓存、agent 二进制 1 小时缓存 |
| `opcache.ini` | 启用 OPcache（原为 Disabled），192MB / 2 万文件 / 2 秒变更检测 |
| `xdebug.ini` | 关闭 xdebug（原来以 develop 模式常驻，整体约慢 2~3 倍） |

## 效果

| | 优化前 | 优化后 |
|---|---|---|
| index.html | 115 KB 裸传 | 43 KB（gzip） |
| wall.php | 65 KB 裸传 | 19 KB（gzip） |
| 静态图片 | 无缓存头 | 30 天 immutable |
| PHP 字节码 | 每请求重新编译 | OPcache 命中 |

## 调试时临时打开 xdebug

改 `xdebug.ini`，把 `;zend_extension=xdebug` 那行的分号去掉并设
`xdebug.mode=debug`，然后 `docker exec random-wallpaper-api sh -c 'kill -USR2 $(cat /usr/local/php/var/run/php-fpm.pid)'`。
