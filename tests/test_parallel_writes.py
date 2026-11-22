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

def writer(storage):
    env = os.environ.copy()
    env["NOXPOLL_DATA_PATH"] = str(storage)
    result = subprocess.run(
        ["php", "-r", PHP], cwd=ROOT, env=env,
        capture_output=True, text=True, timeout=25, check=False,
    )
    if result.returncode:
        raise RuntimeError(f"PHP writer failed: {result.stderr.strip()}")

if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="noxpoll-concurrency-") as directory:
        storage = Path(directory) / "polls.json"
        expected = 20
        with ThreadPoolExecutor(max_workers=8) as executor:
            list(executor.map(lambda _: writer(storage), range(expected)))
        polls = json.loads(storage.read_text(encoding="utf-8"))
        assert len(polls) == expected, f"Expected {expected} polls; got {len(polls)}"
        assert all(re.fullmatch(r"[A-Za-z0-9_-]{8}", poll_id) for poll_id in polls), "Poll IDs must use eight URL-safe characters"
        assert all(p["title"] == "Parallel test" for p in polls.values())
        assert not list(Path(directory).glob(".polls-*")), "Temporary files remain"
        print(f"PASS: {expected} concurrent PHP writer processes preserved every poll")
