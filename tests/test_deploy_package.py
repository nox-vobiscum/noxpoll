"""Isolated safeguards for the deployment package. No network or real poll data."""
import pathlib
import shutil
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "tools/deploy/package.sh"
FILES = (
    "public/.htaccess", "public/index.php", "public/robots.txt",
    "public/router.php", "public/sitemap.xml",
    "public/assets/app.js", "public/assets/apple-touch-icon.png",
    "public/assets/favicon-32.png", "public/assets/favicon.svg",
    "public/assets/icon-192.png", "public/assets/icon-512.png",
    "public/assets/logo.svg", "public/assets/poll.js", "public/assets/rank.js", "public/assets/share.png",
    "public/assets/toolbox-easytimer.ico", "public/assets/toolbox-planning-poker.png",
    "public/assets/styles.css", "src/database.php", "src/info.php", "src/store.php",
)

class PackageTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix="noxpoll-pack-")
        self.addCleanup(self.tmp.cleanup)
        self.repo = pathlib.Path(self.tmp.name) / "repo"
        script = self.repo / "tools/deploy/package.sh"
        script.parent.mkdir(parents=True)
        shutil.copyfile(SCRIPT, script)
        for name in FILES:
            path = self.repo / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(name, encoding="utf8")
        storage = self.repo / "var/polls.json"
        storage.parent.mkdir()
        storage.write_text("PRIVATE-POLL-DATA")
        self.output = pathlib.Path(self.tmp.name) / "out"
        self.script = script

    def run_package(self):
        return subprocess.run(["bash", str(self.script), str(self.output)],
                              capture_output=True, text=True, check=False)

    def test_only_allowed_files_uploaded(self):
        result = self.run_package()
        self.assertEqual(result.returncode, 0, result.stderr)
        actual = sorted(p.relative_to(self.output).as_posix()
                        for p in self.output.rglob("*") if p.is_file())
        self.assertEqual(actual, sorted(FILES))
        self.assertNotIn("PRIVATE-POLL-DATA", "".join(
            p.read_text() for p in self.output.rglob("*") if p.is_file()))

    def test_real_repository_matches_the_inventory(self):
        result = subprocess.run(["bash", str(SCRIPT), str(self.output)], capture_output=True, text=True, check=False)
        self.assertEqual(result.returncode, 0, result.stderr)
        for name in ("public/robots.txt", "public/sitemap.xml"):
            self.assertEqual((self.output / name).read_bytes(), (ROOT / name).read_bytes())

    def test_extra_public_file_fails_closed(self):
        (self.repo / "public/.env").write_text("SECRET")
        result = self.run_package()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Unreviewed runtime file", result.stderr)

    def test_missing_required_file_fails(self):
        (self.repo / "src/store.php").unlink()
        result = self.run_package()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Missing or unsafe runtime file", result.stderr)

    def test_existing_target_not_overwritten(self):
        self.output.mkdir()
        marker = self.output / "keep.txt"
        marker.write_text("KEEP")
        result = self.run_package()
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(marker.read_text(), "KEEP")

if __name__ == "__main__":
    unittest.main()
