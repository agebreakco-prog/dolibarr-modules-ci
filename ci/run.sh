#!/usr/bin/env bash
set -euo pipefail
CUSTOM=$(docker exec doli sh -c 'ls -d /var/www/html/custom 2>/dev/null || true')
[ -n "$CUSTOM" ] || { docker exec doli mkdir -p /var/www/html/custom; CUSTOM=/var/www/html/custom; }
for m in marginguard propalexpire pwdexpiry; do
  docker cp "build/$m" "doli:$CUSTOM/$m"
done
docker exec doli chown -R www-data:www-data "$CUSTOM" || true

docker cp ci/fixconf.php doli:/tmp/fixconf.php
docker exec doli php /tmp/fixconf.php

docker cp ci/doli_test.php doli:/tmp/doli_test.php
# Run as www-data so documents/ files stay writable for Apache
docker exec -u www-data -w /var/www/html doli php -d display_errors=stderr -d error_reporting=-1 /tmp/doli_test.php

bash ci/webcheck.sh

docker logs doli > doli-container.log 2>&1 || true
if grep -E "PHP (Fatal|Parse|Warning|Notice|Deprecated)" doli-container.log | grep -E "custom/(marginguard|propalexpire|pwdexpiry)"; then
  echo "PHP errors/warnings from the modules in the Apache log"
  exit 1
fi
echo "Install test passed"
