#!/usr/bin/env bash
set -euo pipefail

output="${1:?Usage: bash tools/deploy/verify-staging.sh NEW_DIRECTORY}"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
output="$(realpath -m -- "$output")"
cd "$root"

php -l public/index.php
php -l public/router.php
php -l src/database.php
php -l src/info.php
php -l src/store.php
node --check public/assets/app.js
node --check public/assets/poll.js
node --check public/assets/rank.js

php tests/store.php
python3 tests/test_parallel_writes.py
python3 tests/smoke.py
python3 tests/test_ranking.py
python3 tests/test_staging.py
python3 tests/test_deploy_package.py
python3 tests/test_release_workflow.py

bash tools/deploy/package.sh "$output"
(
    cd "$output"
    find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum
)
echo 'Staging candidate verified. FTPS transfer is disabled.'
