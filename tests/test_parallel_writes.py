"""Cross-process writer regression. Never touches development poll data."""
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
from concurrent.futures import ThreadPoolExecutor

ROOT = Path(__file__).resolve().parents[1]
PHP = r"""require 'src/store.php'; create_poll('Parallel test', '', ['2030-06-05']);"""
SEED = r"""require 'src/store.php'; [$id] = create_poll('Expired cleanup seed', '', ['2030-06-05']); with_poll($id, function (&$poll): void { $poll['createdAt'] = '2020-01-01T00:00:00Z'; $poll['voters'] = [['name'=>'seed','votes'=>['2030-06-05'=>'yes'],'proofHash'=>str_repeat('a',64),'updatedAt'=>'2020-01-01T00:00:00Z']]; }, true);"""
CLEANUP = r"""require 'src/store.php'; run_daily_retention_cleanup(new DateTimeImmutable('2025-01-01T00:00:00Z'));"""
LIMITER = r"""require 'src/store.php'; echo consume_rate_limit('create', '198.51.100.7', 1900000000);"""

BRIDGE = r"""require 'tests/database_bridge.php'; echo json_encode(bridge_dump(database()));"""

def php_process(storage, script, label):
    env = os.environ.copy()
    env["NOXPOLL_DATA_PATH"] = str(storage)
    result = subprocess.run(
        ["php", "-r", script], cwd=ROOT, env=env,
        capture_output=True, text=True, timeout=25, check=False,
    )
    if result.returncode:
        raise RuntimeError(f"PHP {label} failed: {result.stderr.strip()}")
    return result.stdout

def writer(storage):
    php_process(storage, PHP, "writer")

def cleaner(storage):
    php_process(storage, CLEANUP, "cleanup")

def seeder(storage):
    php_process(storage, SEED, "cleanup fixture setup")

if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="noxpoll-concurrency-") as directory:
        storage = Path(directory) / "polls.json"
        expected = 20
        storage.write_text("[]", encoding="utf-8")  # documented explicit first installation
        seeder(storage)
        jobs = [writer] * expected + [cleaner, cleaner]
        with ThreadPoolExecutor(max_workers=8) as executor:
            list(executor.map(lambda operation: operation(storage), jobs))
        database = bool(os.environ.get("NOXPOLL_DATABASE_CONFIG"))
        polls = json.loads(php_process(storage, BRIDGE, "dump") if database else storage.read_text(encoding="utf-8"))
        assert len(polls) == expected, f"Expected {expected} polls; got {len(polls)}"
        assert all(poll["title"] != "Expired cleanup seed" for poll in polls.values()), "Expired poll and its responses should be removed"
        assert all(re.fullmatch(r"[A-Za-z0-9_-]{8}", poll_id) for poll_id in polls), "Poll IDs must use eight URL-safe characters"
        assert all(p["title"] == "Parallel test" for p in polls.values())
        assert not list(Path(directory).glob(".polls-*")), "Temporary files remain"
        if not database:
            assert Path(str(storage)+".retention-cleanup-date").read_text(encoding="utf-8") == "2025-01-01\n"
        print(f"PASS: {expected} concurrent writers and two daily cleanups preserved every live poll")
    with tempfile.TemporaryDirectory(prefix="noxpoll-ratelimit-") as directory:
        storage = Path(directory) / "polls.json"
        attempts = 14
        with ThreadPoolExecutor(max_workers=8) as executor:
            results = list(executor.map(lambda _: php_process(storage, LIMITER, "rate limiter"), range(attempts)))
        assert results.count("0") == 6, f"Expected exactly 6 permitted concurrent attempts; got {results}"
        assert all(result == "3600" for result in results if result != "0"), f"Unexpected Retry-After values: {results}"
        state_text = Path(str(storage) + ".ratelimit.json").read_text(encoding="utf-8")
        assert [entry["count"] for entry in json.loads(state_text)["entries"].values()] == [6]
        assert "198.51.100.7" not in state_text, "Limiter state must not contain raw IP addresses"
        assert not storage.exists(), "Rate limiting must not create poll storage"
        assert not list(Path(directory).glob(".polls-*")), "Temporary files remain"
        print(f"PASS: {attempts} concurrent create attempts permitted exactly 6 within one rate-limit window")
