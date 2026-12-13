"""Offline cross-check of a trusted release_ci_event.js snapshot. Never authorizes release."""
import argparse
import json
import os
import re
import subprocess
import sys

import yaml

WORKFLOW = ".github/workflows/workspace-v2-visual-qa.yml"


class Hold(ValueError):
    """Fixed, non-sensitive reason for refusing a snapshot."""


def require(condition, code):
    if not condition:
        raise Hold(code)


def git(*args):
    # No network even in partial clones. Never check out or execute the PR.
    return subprocess.check_output(
        ["git", "--no-replace-objects", *args], stderr=subprocess.DEVNULL,
        env={**os.environ, "GIT_NO_LAZY_FETCH": "1", "GIT_ALLOW_PROTOCOL": ""},
    ).decode("utf-8")


def visual_rules(source):
    # Only the workflow's current grammar: literal, segment wildcard, trailing /**.
    workflow = yaml.load(source, Loader=yaml.BaseLoader)
    trigger = workflow["on"]["pull_request"]
    require(set(trigger) == {"branches", "paths"} and trigger["branches"] == ["main"]
            and workflow["jobs"]["screenshots"]["if"] == "always()", "unknown_visual_policy")
    paths = trigger["paths"]
    require(isinstance(paths, list) and paths, "unknown_visual_policy")
    rules = []
    for entry in paths:
        pattern = entry.removeprefix("!")
        recursive = pattern.endswith("/**")
        stem = pattern[:-3] if recursive else pattern
        require(re.fullmatch(r"[A-Za-z0-9._*/-]+", stem) and "**" not in stem
                and all(part not in ("", ".", "..") for part in stem.split("/")),
                "unsupported_visual_pattern")
        regex = re.escape(stem).replace(r"\*", "[^/]*") + ("/.*" if recursive else "")
        rules.append((not entry.startswith("!"), re.compile(regex, re.DOTALL)))
    require(any(include for include, _ in rules), "unknown_visual_policy")
    return rules


def matches(path, rules):
    selected = False
    for include, regex in rules:
        if regex.fullmatch(path):
            selected = include
    return selected


def positive(value):
    return type(value) is int and value > 0


def inspect(snapshot, pr, base, head):
    require(positive(pr) and all(re.fullmatch("[0-9a-f]{40}", sha) for sha in (base, head))
            and base != head, "invalid_target")
    require(snapshot["status"] == "candidate_for_existing_publisher"
            and snapshot["release_authority"] is False and positive(snapshot["pr"])
            and snapshot["pr"] == pr and snapshot["head"] == head
            and snapshot["policy_sha"] == snapshot["base"] == base, "snapshot_mismatch")
    checks = snapshot["observed_checks"]
    require(isinstance(checks, list) and positive(snapshot["trigger_run"])
            and positive(snapshot["trigger_attempt"]), "invalid_checks")
    names = {row["name"] for row in checks}
    require({"regression", "guard"} <= names <= {"regression", "guard", "screenshots"}
            and len(names) == len(checks), "invalid_checks")
    for key in ("run", "job"):
        require(all(positive(row[key]) for row in checks)
                and len({row[key] for row in checks}) == len(checks), "invalid_checks")
    if "screenshots" in names:
        return "screenshots_observed"

    # A different trigger could itself be Visual. Its path is absent from this summary.
    require(snapshot["trigger_run"] in {row["run"] for row in checks}, "unclassified_trigger")
    require(git("merge-base", base, head).strip() == base, "base_not_integrated")
    # Both names of a move, including deletions, even beyond GitHub's 300-file comparison.
    raw = git("diff", "--no-ext-diff", "--no-textconv", "--no-renames", "--name-only",
              "--no-relative", "--ignore-submodules=none", "-z", base, head, "--")
    require(raw.endswith("\0"), "empty_or_incomplete_diff")
    paths = raw[:-1].split("\0")
    require(all(paths) and len(paths) == len(set(paths)), "invalid_diff")
    require(WORKFLOW not in paths, "screenshots_missing")
    rules = visual_rules(git("cat-file", "blob", base + ":" + WORKFLOW))
    require(not any(matches(path, rules) for path in paths), "screenshots_missing")
    return "outside_visual_paths"


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("pr", type=int)
    parser.add_argument("base")
    parser.add_argument("head")
    args = parser.parse_args()
    try:
        reason = inspect(json.load(sys.stdin), args.pr, args.base, args.head)
        status = "checked"
    except (KeyError, TypeError, AttributeError, ValueError, OSError, subprocess.SubprocessError,
            yaml.YAMLError) as error:
        status = "hold"
        reason = str(error) if isinstance(error, Hold) else "evidence_unavailable"
    print(json.dumps(dict(status=status, reason=reason, release_authority=False)))
    sys.exit(int(status == "hold"))
