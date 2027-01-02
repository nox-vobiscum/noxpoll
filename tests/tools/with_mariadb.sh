#!/usr/bin/env bash
# Runs a command against a private MariaDB on 127.0.0.1:33070 and stops the server afterwards. Needs no root and no socket.
#
#   NOXPOLL_TEST_MARIADB_PORT=33070 tests/tools/with_mariadb.sh DATA_DIRECTORY python3 tests/test_database.py --browser
#
# DATA_DIRECTORY holds test data only and can be reused. --browser also needs NOXPOLL_BROWSER.
set -u
dir=$1; shift; mkdir -p "$dir"
if [ ! -d "$dir/data/mysql" ]; then
    mariadb-install-db --no-defaults --datadir="$dir/data" --auth-root-authentication-method=normal --skip-test-db >"$dir/install.log" 2>&1 || { tail "$dir/install.log"; exit 1; }
fi
mariadbd --no-defaults --datadir="$dir/data" --socket= --pid-file="$dir/pid" --bind-address=127.0.0.1 --port=33070 --innodb-buffer-pool-size=64M >"$dir/server.log" 2>&1 &
server=$!
for _ in $(seq 100); do
    grep -q "ready for connections" "$dir/server.log" 2>/dev/null && break
    kill -0 "$server" 2>/dev/null || break
    sleep .1
done
"$@"; result=$?
kill "$server" 2>/dev/null; wait "$server"
exit "$result"
