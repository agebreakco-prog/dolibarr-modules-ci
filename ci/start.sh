#!/usr/bin/env bash
set -euo pipefail
docker network create dolinet
docker run -d --name db --network dolinet \
  -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=dolibarr \
  -e MARIADB_USER=dolibarr -e MARIADB_PASSWORD=dolibarr \
  mariadb:10.11
# TCP check only succeeds once the init phase (skip-networking) is over
for i in $(seq 90); do
  if docker exec db mariadb -h127.0.0.1 -udolibarr -pdolibarr -e 'SELECT 1' dolibarr >/dev/null 2>&1; then echo "MariaDB ready"; break; fi
  sleep 2
done

IMG=dolibarr/dolibarr:20
docker pull "$IMG" || { IMG=tuxgasy/dolibarr:20; docker pull "$IMG"; }
echo "Using image $IMG"
docker run -d --name doli --network dolinet -p 8080:80 \
  -e DOLI_DB_TYPE=mysqli -e DOLI_DB_HOST=db -e DOLI_DB_HOST_PORT=3306 \
  -e DOLI_DB_NAME=dolibarr -e DOLI_DB_USER=dolibarr -e DOLI_DB_PASSWORD=dolibarr \
  -e DOLI_ADMIN_LOGIN=admin -e DOLI_ADMIN_PASSWORD=ci-admin-pass \
  -e DOLI_INSTALL_AUTO=1 -e DOLI_INIT_DEMO=0 \
  -e DOLI_URL_ROOT=http://localhost:8080 -e PHP_INI_DATE_TIMEZONE=UTC \
  "$IMG"

for i in $(seq 120); do
  if curl -fsS http://localhost:8080/index.php 2>/dev/null | grep -q 'name="username"'; then echo "Dolibarr up after $((i*5))s"; break; fi
  sleep 5
done
if ! curl -fsS http://localhost:8080/index.php | grep -q 'name="username"'; then
  docker logs doli 2>&1 | tail -n 200
  exit 1
fi
docker exec doli php -v
docker exec doli sh -c 'grep -n "main_document_root\|main_url_root" /var/www/html/conf/conf.php'
