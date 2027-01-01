"""Local release-policy regression; no Actions dispatch, FTPS or real GitHub request."""
import contextlib
import importlib.util
import io
import json
import os
import pathlib
import re
import subprocess
import sys
import unittest
from unittest import mock

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location("release", ROOT / "tools/deploy/validate-release.py")
release = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(release)
WORKFLOW = (ROOT / ".github/workflows/deploy.yml").read_text()


class ReleasePolicyTests(unittest.TestCase):
    def setUp(self):
        self.sha = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
        self.env = {
            "GITHUB_REPOSITORY_OWNER": "nox-vobiscum",
            "GITHUB_REPOSITORY": "nox-vobiscum/noxpoll",
            "GITHUB_EVENT_NAME": "workflow_dispatch",
            "GITHUB_REF": "refs/heads/main",
            "GITHUB_ACTOR": "nox-vobiscum",
            "GITHUB_TRIGGERING_ACTOR": "nox-vobiscum",
            "GITHUB_WORKFLOW_REF": "nox-vobiscum/noxpoll/.github/workflows/deploy.yml@refs/heads/main",
            "GITHUB_WORKFLOW_SHA": self.sha,
            "GITHUB_SHA": self.sha,
            "RELEASE_SHA": self.sha,
            "CONFIRM_RELEASE_SHA": self.sha,
            "GH_TOKEN": "LOCAL-FAKE-TOKEN",
            "NOXPOLL_DEPLOY_ENABLED": "false",
            "NOXPOLL_PRODUCTION_DEPLOY_ENABLED": "false",
        }

    def test_valid_dispatch(self):
        self.assertEqual(release.validate_dispatch(self.env), self.sha)

    def test_invalid_dispatch_contexts(self):
        cases = [
            ("RELEASE_SHA", "", "40-character"),
            ("RELEASE_SHA", self.sha[:7], "40-character"),
            ("RELEASE_SHA", self.sha.upper(), "40-character"),
            ("RELEASE_SHA", "$(touch /tmp/not-executed)", "40-character"),
            ("CONFIRM_RELEASE_SHA", "0" * 40, "confirmation"),
            ("GITHUB_ACTOR", "another-user", "actors"),
            ("GITHUB_TRIGGERING_ACTOR", "another-user", "actors"),
            ("GITHUB_TRIGGERING_ACTOR", "", "actors"),
            ("GITHUB_REF", "refs/heads/develop", "main ref"),
            ("GITHUB_REF", "refs/tags/main", "main ref"),
            ("GITHUB_EVENT_NAME", "push", "manual"),
            ("GITHUB_WORKFLOW_REF", "nox-vobiscum/noxpoll/.github/workflows/deploy.yml@refs/heads/develop", "workflow ref"),
            ("GITHUB_WORKFLOW_SHA", "0" * 40, "workflow revisions"),
            ("GITHUB_SHA", "0" * 40, "workflow revisions"),
            ("GITHUB_REPOSITORY_OWNER", "", "identity"),
        ]
        for key, value, message in cases:
            with self.subTest(key=key, value=value), self.assertRaisesRegex(ValueError, message):
                release.validate_dispatch(dict(self.env, **{key: value}))
        # A new input cannot upgrade an old workflow/dispatch revision.
        newer = dict(self.env, RELEASE_SHA="0" * 40, CONFIRM_RELEASE_SHA="0" * 40)
        with self.assertRaisesRegex(ValueError, "workflow revisions"):
            release.validate_dispatch(newer)

    def run_guard(self, remote_sha=None, env=None, response=None):
        payload = response if response is not None else {
            "ref": "refs/heads/main", "object": {"type": "commit", "sha": remote_sha or self.sha}
        }
        with mock.patch.dict(os.environ, env or self.env, clear=True), \
                mock.patch.object(release.urllib.request, "urlopen", return_value=io.StringIO(json.dumps(payload))) as request, \
                contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()), \
                contextlib.chdir(ROOT):
            result = release.main()
        return result, request

    def test_guard_checks_real_checkout_and_authenticated_remote_response(self):
        result, request = self.run_guard()
        self.assertEqual(result, 0)
        actual = request.call_args.args[0]
        self.assertEqual(actual.full_url, "https://api.github.com/repos/nox-vobiscum/noxpoll/git/ref/heads/main")
        self.assertEqual(actual.get_header("Authorization"), "Bearer LOCAL-FAKE-TOKEN")

    def test_stale_main_including_rerun_is_rejected(self):
        self.assertEqual(self.run_guard(remote_sha="0" * 40)[0], 1)

    def test_unexpected_checkout_is_rejected_before_network(self):
        env = dict(self.env, RELEASE_SHA="0" * 40, CONFIRM_RELEASE_SHA="0" * 40,
                   GITHUB_SHA="0" * 40, GITHUB_WORKFLOW_SHA="0" * 40)
        result, request = self.run_guard(env=env)
        self.assertEqual(result, 1)
        request.assert_not_called()

    def test_missing_token_and_unexpected_remote_ref_fail_closed(self):
        self.assertEqual(self.run_guard(env=dict(self.env, GH_TOKEN=""))[0], 1)
        self.assertEqual(self.run_guard(response={"ref": "refs/heads/develop", "object": {"type": "commit", "sha": self.sha}})[0], 1)

    def test_unavailable_github_fails_without_disclosing_token(self):
        error = io.StringIO()
        with mock.patch.dict(os.environ, self.env, clear=True), \
                mock.patch.object(release.urllib.request, "urlopen", side_effect=OSError("LOCAL-FAKE-TOKEN")), \
                contextlib.redirect_stderr(error), contextlib.chdir(ROOT):
            self.assertEqual(release.main(), 1)
        self.assertNotIn("LOCAL-FAKE-TOKEN", error.getvalue())


class WorkflowContractTests(unittest.TestCase):
    def setUp(self):
        # Narrow inspection of this workflow's step blocks; no YAML dependency.
        matches = list(re.finditer(r"^      - name: (.+)$", WORKFLOW, re.M))
        self.steps = [(m.group(1), WORKFLOW[m.start():matches[i + 1].start() if i + 1 < len(matches) else len(WORKFLOW)])
                      for i, m in enumerate(matches)]

    def test_manual_inputs_and_owner_main_job_guard(self):
        triggers = WORKFLOW.split("\non:\n", 1)[1].split("\npermissions:", 1)[0]
        self.assertEqual(re.findall(r"^  (\w+):", triggers, re.M), ["workflow_dispatch"])
        for name in ("release_sha", "confirm_release_sha"):
            self.assertRegex(triggers, rf"      {name}:\n        description: [^\n]+\n        required: true\n        type: string")
        guard = "github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main' && github.actor == github.repository_owner && github.triggering_actor == github.repository_owner"
        self.assertIn(f"    if: {guard}\n", WORKFLOW)
        self.assertIn("RELEASE_SHA: ${{ inputs.release_sha }}", WORKFLOW)
        self.assertIn("CONFIRM_RELEASE_SHA: ${{ inputs.confirm_release_sha }}", WORKFLOW)
        checkout = self.steps[0][1]
        self.assertIn("ref: ${{ github.sha }}", checkout)
        self.assertIn("persist-credentials: false", checkout)

    def test_all_checks_precede_transfer_and_refresh_main_twice(self):
        names = [name for name, _ in self.steps]
        sequence = ["Checkout dispatch revision", "Validate production release authorization",
                    "Check PHP and JavaScript syntax", "Run isolated regression tests",
                    "Run the storage scenarios against MariaDB",
                    "Package reviewed runtime files only", "Revalidate release immediately before transfer",
                    "Check production FTPS configuration",
                    "Strict FTPS deployment (enabled after separate production GO)"]
        self.assertEqual(names[:len(sequence)], sequence)
        guards = [block for _, block in self.steps if "run: python3 tools/deploy/validate-release.py" in block]
        self.assertEqual(len(guards), 2)
        for block in guards:
            self.assertIn("GH_TOKEN: ${{ github.token }}", block)
            self.assertNotRegex(block, re.compile(r"^        if:", re.M), "Authorization must run even with the gate disabled")
        self.assertNotIn("continue-on-error", WORKFLOW)
        self.assertNotIn("always()", WORKFLOW)
        for command in ("php tests/store.php", "python3 tests/test_parallel_writes.py",
                        "python3 tests/smoke.py", "python3 tests/test_deploy_package.py",
                        "python3 tests/test_release_workflow.py"):
            self.assertIn(command, dict(self.steps)["Run isolated regression tests"])
        self.assertIn("run: python3 -u tests/test_database.py", dict(self.steps)["Run the storage scenarios against MariaDB"])

    def test_disabled_gate_cannot_reach_credentials_or_transfer(self):
        gated = [block for _, block in self.steps if "secrets.NOXPOLL_FTPS_" in block]
        self.assertEqual(len(gated), 2)
        for block in gated:
            condition = re.search(r"^        if: (.+)$", block, re.M).group(1)
            self.assertEqual(condition, "vars.NOXPOLL_PRODUCTION_DEPLOY_ENABLED == 'true'")
            # Evaluate the exact restricted condition, not a simulated Actions run.
            variable, expected = re.fullmatch(r"vars\.(\w+) == '([^']+)'", condition).groups()
            self.assertEqual(variable, "NOXPOLL_PRODUCTION_DEPLOY_ENABLED")
            for value in ("false", "", "False"):
                with self.subTest(value=value):
                    self.assertFalse(value.casefold() == expected.casefold())
            # GitHub expression string equality ignores case.
            self.assertTrue("TRUE".casefold() == expected.casefold())
        skipped = dict(self.steps)["Explain skipped transfer"]
        self.assertIn("if: vars.NOXPOLL_PRODUCTION_DEPLOY_ENABLED != 'true'", skipped)
        self.assertIn("Deploy skipped: NOXPOLL_PRODUCTION_DEPLOY_ENABLED is not true.", skipped)
        self.assertNotIn("NOXPOLL_DEPLOY_ENABLED", WORKFLOW)

    def test_production_and_retired_legacy_gates_are_independent(self):
        # Pinned historical FTPS condition, verified from deployed revision
        # f32e6a2b4f5788e2039e63bd77da22dacce596e9 (.github/workflows/deploy.yml).
        # Keep this fixture independent of the new workflow; no Git history or
        # network is required on a shallow Actions checkout.
        legacy = "vars.NOXPOLL_DEPLOY_ENABLED == 'true'"
        current = [re.search(r"^        if: (.+)$", block, re.M).group(1)
                   for _, block in self.steps if "secrets.NOXPOLL_FTPS_" in block]
        self.assertEqual(len(current), 2)

        def enabled(condition, variables):
            variable, expected = re.fullmatch(r"vars\.(\w+) == '([^']+)'", condition).groups()
            # Unset vars resolve to empty strings; GitHub equality ignores case.
            return variables.get(variable, "").casefold() == expected.casefold()

        cases = [
            ({}, False, False),
            ({"NOXPOLL_PRODUCTION_DEPLOY_ENABLED": "true"}, False, True),
            ({"NOXPOLL_DEPLOY_ENABLED": "false", "NOXPOLL_PRODUCTION_DEPLOY_ENABLED": "true"}, False, True),
            ({"NOXPOLL_DEPLOY_ENABLED": "true"}, True, False),
            ({"NOXPOLL_DEPLOY_ENABLED": "true", "NOXPOLL_PRODUCTION_DEPLOY_ENABLED": "false"}, True, False),
            ({"NOXPOLL_STAGING_DEPLOY_ENABLED": "true"}, False, False),
        ]
        for variables, old_enabled, new_enabled in cases:
            with self.subTest(variables=variables):
                self.assertEqual(enabled(legacy, variables), old_enabled)
                for condition in current:
                    self.assertEqual(enabled(condition, variables), new_enabled)
        self.assertNotIn("vars.NOXPOLL_STAGING_DEPLOY_ENABLED", WORKFLOW)

    def test_existing_transfer_and_state_protections(self):
        transfer = next(block for _, block in self.steps if "FTP-Deploy-Action@" in block)
        for setting in ("SamKirkland/FTP-Deploy-Action@v4.3.5", "server-dir: /\n",
                        "protocol: ftps", "port: 21", "security: strict",
                        "state-name: .noxpoll-ftps-state.json", "dangerous-clean-slate: false",
                        "var/**", "**/var/**", "local-dir: ${{ runner.temp }}/noxpoll-release/"):
            self.assertIn(setting, transfer)
        self.assertIn("group: noxpoll-production\n  cancel-in-progress: false", WORKFLOW)
        self.assertIn("permissions:\n  contents: read", WORKFLOW)
        self.assertNotIn("environment:", WORKFLOW)


if __name__ == "__main__":
    unittest.main()
