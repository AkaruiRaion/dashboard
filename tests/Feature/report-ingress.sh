#!/usr/bin/env bash
# Run on Linux with Nginx and PHP-FPM. Uses private sockets and a single temporary FPM worker.
set -euo pipefail
project=$(cd "$(dirname "$0")/../.." && pwd)
work=$(mktemp -d)
nginx_pid=
fpm_pid=
cleanup() {
    if [[ -n $nginx_pid ]]; then kill "$nginx_pid" 2>/dev/null || true; fi
    if [[ -n $fpm_pid ]]; then kill "$fpm_pid" 2>/dev/null || true; fi
    wait 2>/dev/null || true
    rm -rf -- "$work"
}
trap cleanup EXIT
mkdir -p "$work"/{public,storage/framework/report-windows,logs}
windows="$work/storage/framework/report-windows"
module=${NGINX_PERL_MODULE:-/usr/lib/nginx/modules/ngx_http_perl_module.so}
params=${FASTCGI_PARAMS:-/etc/nginx/fastcgi_params}
nginx=${NGINX:-nginx}
fpm=${PHP_FPM:-php-fpm8.5}
{
    if [[ -f $module ]]; then echo "load_module $module;"; fi
    echo "daemon off; pid $work/nginx.pid; error_log $work/nginx.log;"
    echo "user $(id -un) $(id -gn); events {} http {"
    echo "client_body_temp_path $work/body; fastcgi_temp_path $work/fastcgi;"
    sed "s|/etc/nginx/dashboard|$project/resources/nginx|g" "$project/resources/nginx/report-window.conf"
    sed -e "s|/srv/dashboard/current/public|$work/public|g" \
        -e "s|listen 443 ssl;|listen unix:$work/http.sock;|g" \
        -e '/^[[:space:]]*ssl_certificate/d' \
        -e "s|/var/log/nginx/dashboard-reports.log|$work/requests.log|g" \
        -e "s|include fastcgi_params;|include $params;|g" \
        -e "s|/run/php/dashboard.sock|$work/fpm.sock|g" "$project/resources/nginx/dashboard.conf"
    echo '}'
} > "$work/nginx.conf"
cat > "$work/fpm.conf" <<EOF
[global]
error_log = $work/fpm.log
[test]
listen = $work/fpm.sock
user = $(id -un)
group = $(id -gn)
pm = static
pm.max_children = 1
EOF
cat > "$work/public/index.php" <<'PHP'
<?php
$root = dirname(__DIR__);
if (str_starts_with($_SERVER['REQUEST_URI'], '/occupy')) {
    touch($root.'/occupied');
    while (! file_exists($root.'/release')) { usleep(20000); clearstatcache(); }
    exit;
}
$received = $_SERVER['DASHBOARD_RECEIVED_AT'] ?? '';
$scope = $_SERVER['DASHBOARD_REPORT_WINDOW'] ?? '';
$id = $_SERVER['DASHBOARD_REQUEST_ID'] ?? '';
$deadline = (int) substr(strrchr($scope, '.'), 1);
if (! is_numeric($received) || $received >= $deadline) {
    http_response_code(422);
} elseif (! file_exists("$root/storage/framework/report-windows/$scope.$id.pending")) {
    http_response_code(503);
} elseif (str_starts_with($_SERVER['REQUEST_URI'], '/admin/daily-reports/publish')) {
    http_response_code(409);
} else {
    header('X-Report-Saved: 1');
}
PHP
"$nginx" -t -p "$work/" -c "$work/nginx.conf"
"$fpm" -F -R -y "$work/fpm.conf" > "$work/fpm.out" 2>&1 &
fpm_pid=$!
"$nginx" -p "$work/" -c "$work/nginx.conf" &
nginx_pid=$!
for ((i=0; i<100; i++)); do
    if [[ -S $work/http.sock && -S $work/fpm.sock ]]; then break; fi
    sleep 0.05
done
http=(curl --silent --show-error --max-time 100 --unix-socket "$work/http.sock")
"${http[@]}" http://localhost/occupy > /dev/null &
for ((i=0; i<100; i++)); do [[ -e $work/occupied ]] && break; sleep 0.05; done
test -e "$work/occupied"

cutoff=$(( $(date +%s) + 5 ))
scope="1.2026-11-06.$cutoff"
other="2.2026-11-06.$cutoff"
touch "$windows/$scope" "$windows/$other"
"${http[@]}" -X POST -o /dev/null -w '%{http_code}' "http://localhost/admin/data-entry/1?report_window=$scope" > "$work/draft" &
draft_pid=$!
"${http[@]}" -X POST -o /dev/null -w '%{http_code}' "http://localhost/admin/daily-reports/publish?report_window=$scope" > "$work/publish" &
publish_pid=$!
shopt -s nullglob
for ((i=0; i<50; i++)); do
    tickets=("$windows/$scope".*.pending)
    [[ ${#tickets[@]} == 2 ]] && break
    sleep 0.05
done
test "${#tickets[@]}" = 2
sleep "$((cutoff + 60 - $(date +%s)))"
if flock -xn "$windows/$scope" true; then echo 'Closed with requests still queued' >&2; exit 1; fi
flock -xn "$windows/$other" true
touch "$work/release"
wait "$draft_pid" "$publish_pid"
test "$(cat "$work/draft")" = 200
test "$(cat "$work/publish")" = 409
test "$("${http[@]}" -X POST -o /dev/null -w '%{http_code}' "http://localhost/admin/data-entry/1?report_window=$scope")" = 422
flock -x -w 2 "$windows/$scope" true
tickets=("$windows/$scope".*.pending)
test "${#tickets[@]}" = 0
echo 'Passed: queued save and failed completion at cutoff + 60s, independent closure, late rejection and cleanup.'
