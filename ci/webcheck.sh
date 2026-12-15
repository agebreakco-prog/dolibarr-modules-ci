#!/usr/bin/env bash
# Log in as admin and open the module setup pages; fail on PHP errors in the HTML.
# Then log in as cipwd (flagged by ci/doli_test.php) and check the PwdExpiry redirect and change form.
set -euo pipefail
B=http://localhost:8080
J=$(mktemp)
TOKEN=$(curl -fsS -c "$J" -b "$J" "$B/index.php" | grep -o 'name="token" value="[^"]*"' | head -n1 | sed 's/.*value="//;s/"$//')
curl -fsS -c "$J" -b "$J" -o /dev/null -d "token=$TOKEN&actionlogin=login&loginfunction=loginfunction&username=admin&password=ci-admin-pass" "$B/index.php?mainmenu=home"
for p in custom/marginguard/admin/setup.php custom/propalexpire/admin/setup.php custom/pwdexpiry/admin/setup.php custom/pwdexpiry/changepassword.php; do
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

# PwdExpiry: a user with an admin-set password is sent to the change page until they change it
K=$(mktemp)
loc() { { grep -i '^Location:' "$1" || true; } | tail -n1 | tr -d '\r' | sed 's/^[Ll]ocation: *//'; }
TOKEN=$(curl -fsS -c "$K" -b "$K" "$B/index.php" | grep -o 'name="token" value="[^"]*"' | head -n1 | sed 's/.*value="//;s/"$//')
curl -sS -c "$K" -b "$K" -D h1.txt -o /dev/null -d "token=$TOKEN&actionlogin=login&loginfunction=loginfunction&username=cipwd&password=Ci-Pwd-Web-Start-2026" "$B/index.php?mainmenu=home"
L1=$(loc h1.txt); echo "cipwd login -> $L1"
case "$L1" in *pwdexpiry/changepassword.php*) ;; *) echo "Login did not land on the change page"; exit 1;; esac
curl -sS -c "$K" -b "$K" -D h2.txt -o /dev/null "$B/index.php"
L2=$(loc h2.txt); echo "cipwd home page -> $L2"
case "$L2" in *pwdexpiry/changepassword.php*) ;; *) echo "Other page did not redirect to the change page"; exit 1;; esac
curl -sS -c "$K" -b "$K" -o cp.html "$B/custom/pwdexpiry/changepassword.php"
grep -q 'name="pwdexpiry_new1"' cp.html || { echo "Change form missing"; exit 1; }
if grep -Eiq '(Fatal error|Parse error|Warning:|Notice:|Deprecated:|Uncaught)' cp.html; then grep -Ei -m5 '(Fatal error|Parse error|Warning:|Notice:|Deprecated:|Uncaught)' cp.html; exit 1; fi
T2=$(grep -o 'name="token" value="[^"]*"' cp.html | head -n1 | sed 's/.*value="//;s/"$//')
# Wrong current password is refused (stays on the page)
curl -sS -c "$K" -b "$K" -o cp2.html -d "token=$T2&action=change&pwdexpiry_current=wrong-one&pwdexpiry_new1=Ci-Pwd-Web-New-2026&pwdexpiry_new2=Ci-Pwd-Web-New-2026" "$B/custom/pwdexpiry/changepassword.php"
grep -q 'name="pwdexpiry_new1"' cp2.html || { echo "Wrong current password not handled"; exit 1; }
T3=$(grep -o 'name="token" value="[^"]*"' cp2.html | head -n1 | sed 's/.*value="//;s/"$//')
curl -sS -c "$K" -b "$K" -D h3.txt -o /dev/null -d "token=$T3&action=change&pwdexpiry_current=Ci-Pwd-Web-Start-2026&pwdexpiry_new1=Ci-Pwd-Web-New-2026&pwdexpiry_new2=Ci-Pwd-Web-New-2026" "$B/custom/pwdexpiry/changepassword.php"
L3=$(loc h3.txt); echo "change submit -> $L3"
case "$L3" in *index.php*) ;; *) echo "Password change did not redirect to home"; exit 1;; esac
code=$(curl -sS -c "$K" -b "$K" -D h4.txt -o home.html -w '%{http_code}' "$B/index.php")
echo "after change: index.php -> HTTP $code $(loc h4.txt)"
# Core may redirect (e.g. admin/index.php "setupnotcomplete" on a bare install); only the change page is a failure
case "$(loc h4.txt)" in *pwdexpiry/changepassword.php*) echo "Still redirected to the change page after the change"; exit 1;; esac
if [ "$code" != "200" ]; then
  code=$(curl -sS -L -c "$K" -b "$K" -o home.html -w '%{http_code} %{url_effective}' "$B/index.php")
  echo "followed: $code"
  case "$code" in *pwdexpiry/changepassword.php*) echo "Ended on the change page after the change"; exit 1;; esac
fi
if grep -q 'name="username"' home.html; then echo "Session lost after the change"; exit 1; fi
echo "PwdExpiry web flow OK"
