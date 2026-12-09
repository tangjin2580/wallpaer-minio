#!/bin/sh
# 把本目录的优化配置灌进容器并热加载（容器重建后跑一次即可恢复）。
#
# 用法（在宿主机上）：
#   docker exec random-wallpaper-api sh /var/www/html/server/apply.sh
#
# /var/www/html 挂载自宿主 /data/chevereto/www，所以本目录在宿主上就是
# /data/chevereto/www/server/
set -e
D=/var/www/html/server

cp "$D/nginx.conf"   /etc/nginx/nginx.conf
cp "$D/default.conf" /etc/nginx/sites-enabled/default.conf
cp "$D/opcache.ini"  /usr/local/etc/php/conf.d/opcache.ini
cp "$D/xdebug.ini"   /usr/local/etc/php/conf.d/xdebug.ini

# reload 前先校验，配置写错也不会把站点搞挂
nginx -t
nginx -s reload
# 该镜像没有落 pid 文件，退化为取最老的 php-fpm 进程（即 master）
P=$(cat /usr/local/php/var/run/php-fpm.pid 2>/dev/null || pgrep -o php-fpm)
kill -USR2 "$P"
echo "php-fpm master=$P reloaded"
echo "配置已生效"
