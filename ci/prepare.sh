#!/usr/bin/env bash
# Put the modules into build/<name>/ : use the source folder if present, else unzip the release zip.
set -euo pipefail
rm -rf build && mkdir -p build
for m in marginguard propalexpire pwdexpiry; do
  if [ -d "$m/core/modules" ]; then
    cp -r "$m" build/
  elif [ -f "module_$m-1.0.0.zip" ]; then
    unzip -q "module_$m-1.0.0.zip" -d build
  else
    echo "No source for $m"; exit 1
  fi
  test -d "build/$m/core/modules"
done
find build -type f | sort
