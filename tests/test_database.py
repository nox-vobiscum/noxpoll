"""Runs the storage scenarios against a real MariaDB. Creates and drops only databases named noxpoll_test_*.

Needs a disposable server: NOXPOLL_TEST_MARIADB_PORT (host 127.0.0.1) and optionally NOXPOLL_TEST_MARIADB_USER/_PASSWORD
of an administrator (default root without password). "--browser" adds the five browser suites.
"""
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from concurrent.futures import ThreadPoolExecutor

ROOT = Path(__file__).resolve().parents[1]
PORT = os.environ.get("NOXPOLL_TEST_MARIADB_PORT")
ADMIN = r"""$p = new PDO('mysql:host=127.0.0.1;port='.getenv('NOXPOLL_TEST_MARIADB_PORT'), getenv('NOXPOLL_TEST_MARIADB_USER') ?: 'root', (string)getenv('NOXPOLL_TEST_MARIADB_PASSWORD'));
foreach (explode(';;', stream_get_contents(STDIN)) as $sql) $p->query($sql)->closeCursor(); echo $p->query('SELECT VERSION()')->fetchColumn();"""
# Characters that settings, DSN and shell could trip over.
PASSWORD = 'p=a ss;"1#'
SUITES = {
    "database": ["php", "tests/database.php"],
    "http": [sys.executable, "tests/smoke.py"],
    "parallel": [sys.executable, "tests/test_parallel_writes.py"],
}
BROWSER = {name: ["node", f"tests/{name}_browser.mjs"] for name in ("participant_code", "language", "menu", "times", "live")}


def admin(*statements):
    return subprocess.run(["php", "-r", ADMIN], input=";;".join(statements), text=True, capture_output=True, check=True, cwd=ROOT).stdout


def run(name, command, directory):
    database = f"noxpoll_test_{name}"
    admin(f"DROP DATABASE IF EXISTS {database}", f"CREATE DATABASE {database} CHARACTER SET utf8mb4",
          f"CREATE OR REPLACE USER {database}@'%' IDENTIFIED BY '{PASSWORD}'",
          f"GRANT ALL ON {database}.* TO {database}@'%'")
    config = directory / f"{name}.conf"
    config.write_text(f"# test\nhost = 127.0.0.1\nport = {PORT}\nname = {database}\nuser = {database}\npassword = {PASSWORD}\n", encoding="utf-8")
    environment = {**os.environ, "NOXPOLL_DATABASE_CONFIG": str(config)}
    try:
        subprocess.run(["php", "tests/database_bridge.php", "create"], cwd=ROOT, env=environment, check=True)
        return subprocess.run(command, cwd=ROOT, env=environment, text=True, capture_output=True)
    finally:
        admin(f"DROP DATABASE {database}", f"DROP USER {database}@'%'")


if __name__ == "__main__":
    if not PORT:
        sys.exit("NOT RUN: set NOXPOLL_TEST_MARIADB_PORT to a disposable MariaDB server.")
    print("MariaDB", admin("SELECT 1"))
    suites = {**SUITES, **(BROWSER if "--browser" in sys.argv else {})}
    failed = False
    with tempfile.TemporaryDirectory(prefix="noxpoll-db-") as directory, ThreadPoolExecutor(max_workers=len(suites)) as executor:
        jobs = {name: executor.submit(run, name, command, Path(directory)) for name, command in suites.items()}
        for name, job in jobs.items():
            result = job.result()
            failed |= result.returncode != 0
            print(f"{'PASS' if result.returncode == 0 else 'FAIL'}: {name}")
            if result.returncode:
                print(result.stdout[-1500:], result.stderr[-3000:])
    sys.exit(1 if failed else 0)
