#!/usr/bin/env bash
# Log in as admin and open both module setup pages; fail on PHP errors in the HTML.
set -euo pipefail
B=http://localhost:8080
J=$(mktemp)
TOKEN=$(curl -fsS -c "$J" -b "$J" "$B/index.php" | grep -o 'name="token" value="[^"]*"' | head -n1 | sed 's/.*value="//;s/"$//')
curl -fsS -c "$J" -b "$J" -o /dev/null -d "token=$TOKEN&actionlogin=login&loginfunction=loginfunction&username=admin&password=ci-admin-pass" "$B/index.php?mainmenu=home"
for p in custom/marginguard/admin/setup.php custom/propalexpire/admin/setup.php; do
  code=$(curl -sS -c "$J" -b "$J" -o page.html -w '%{http_code}' "$B/$p")
  echo "$p -> HTTP $code, $(wc -c < page.html) bytes"
  if [ "$code" != "200" ]; then exit 1; fi
  if grep -q 'name="username"' page.html; then echo "Not logged in"; exit 1; fi
  if grep -Eiq '(Fatal error|Parse error|Warning:|Notice:|Deprecated:|Uncaught)' page.html; then
    grep -Ei -m5 '(Fatal error|Parse error|Warning:|Notice:|Deprecated:|Uncaught)' page.html
    exit 1
  fi
  grep -o '<title>[^<]*</title>' page.html || true
done
