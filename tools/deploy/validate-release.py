#!/usr/bin/env python3
"""Fail-closed production authorization; read-only Git and GitHub queries only."""
import json
import os
import re
import subprocess
import sys
import urllib.request


def validate_dispatch(env):
    owner = env.get("GITHUB_REPOSITORY_OWNER", "")
    repository = env.get("GITHUB_REPOSITORY", "")
    if not owner or not re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", repository):
        raise ValueError("Missing or invalid repository identity.")
    if repository.split("/")[0] != owner:
        raise ValueError("Repository Owner does not match repository identity.")
    if env.get("GITHUB_EVENT_NAME") != "workflow_dispatch":
        raise ValueError("Production release requires manual dispatch.")
    if env.get("GITHUB_REF") != "refs/heads/main":
        raise ValueError("Production release requires the main ref.")
    if env.get("GITHUB_ACTOR") != owner or env.get("GITHUB_TRIGGERING_ACTOR") != owner:
        raise ValueError("Original and re-run actors must both be the repository Owner.")
    if env.get("GITHUB_WORKFLOW_REF") != f"{repository}/.github/workflows/deploy.yml@refs/heads/main":
        raise ValueError("Unexpected production workflow ref.")
    expected = env.get("RELEASE_SHA", "")
    if not re.fullmatch(r"[0-9a-f]{40}", expected):
        raise ValueError("A full lowercase 40-character release SHA is required.")
    if env.get("CONFIRM_RELEASE_SHA") != expected:
        raise ValueError("Release confirmation does not match.")
    if env.get("GITHUB_SHA") != expected or env.get("GITHUB_WORKFLOW_SHA") != expected:
        raise ValueError("Release SHA must match both dispatch and workflow revisions.")
    return expected


def read_remote_main(env):
    token = env.get("GH_TOKEN", "")
    if not token:
        raise ValueError("Read-only GitHub token is required to refresh main.")
    request = urllib.request.Request(
        f"https://api.github.com/repos/{env['GITHUB_REPOSITORY']}/git/ref/heads/main",
        headers={"Authorization": f"Bearer {token}",
                 "Accept": "application/vnd.github+json",
                 "X-GitHub-Api-Version": "2022-11-28"},
    )
    with urllib.request.urlopen(request, timeout=20) as response:
        ref = json.load(response)
    if ref.get("ref") != "refs/heads/main" or ref.get("object", {}).get("type") != "commit":
        raise ValueError("Unexpected GitHub main response.")
    return ref["object"]["sha"]


def main():
    try:
        expected = validate_dispatch(os.environ)
        checkout = subprocess.check_output(
            ["git", "rev-parse", "HEAD"], text=True, stderr=subprocess.DEVNULL
        ).strip()
        if checkout != expected:
            raise ValueError("Checkout does not match the authorized release SHA.")
        if read_remote_main(os.environ) != expected:
            raise ValueError("Main has changed; a fresh Owner dispatch is required.")
    except (ValueError, KeyError, OSError, subprocess.SubprocessError):
        # Do not echo API bodies, headers, tokens or attacker-controlled input.
        print("::error::Production authorization failed. Check Owner, ref, SHA, confirmation and current main; GitHub must be reachable.", file=sys.stderr)
        return 1
    print(f"Verified Owner-authorized production revision: {expected}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
