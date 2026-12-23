#!/bin/bash
# Полный прогон: tests/run.sh [php]. Нужны PHP 8.3 с pdo_sqlite, Python 3 и пакет bcrypt.
set -e
cd "$(dirname "$0")/.."
PHP=${1:-php}
. tests/env.sh
rm -rf build && mkdir build
python3 tests/build.py . build/site
"$PHP" tests/unit.php build/site
python3 tests/integ.py . "$PWD/build" "$PHP"
