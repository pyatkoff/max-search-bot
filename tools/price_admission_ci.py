"""Read CI evidence for a merged APP release without executing its checkout.

Called by the independent authority after selecting the exact release and before
issuing an unchanged-surface manifest. CI provenance alone is not an admission.
"""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener


REPOSITORY = "pyatkoff/max-search-bot"
REPO_ID = 1342493152
API = f"https://api.github.com/repos/{REPOSITORY}"
# The reviewed release defines the CI policy. A candidate cannot choose it.
POLICY = "c6bb28a031dce0a460d69b2fe01c7b7cf9a2e795"
SCOPE = ".github/workflows/ci-change-scope.yml"
REGRESSION = (340550044, "Regression tests", ".github/workflows/regression-tests.yml")
GUARD = (348353174, "Retired domain guard", ".github/workflows/retired-domain-guard.yml")
POLICY_MODULES = (
    "ci_change_scope", "release_priority", "deployment_release", "release_slot_close",
    "pr1751_monitor_recovery", "release_slot_1751_terminal", "release_slot_1701_recovery",
    "partial_install_1818_forward", "partial_install_1721_forward", "partial_install_1702_forward",
    "partial_install_1662_forward", "partial_install_1702_evidence", "unstarted_1704_forward",
    "exhausted_verify_1664_forward",
)
# Extensionless require() tests the exact path before the .js sibling. Absence
# and file modes matter, including additions of package/module policy files.
POLICY_PATHS = (
    REGRESSION[2], GUARD[2], SCOPE, "package.json", "tools/package.json", ".gitattributes",
    "tools/.gitattributes", ".github/.gitattributes", ".github/workflows/.gitattributes",
    *(f"tools/{name}{ext}" for name in POLICY_MODULES for ext in ("", ".js")),
)


def require(value, message):
    if not value:
        raise ValueError(message)


def sha(value):
    require(isinstance(value, str) and re.fullmatch("[0-9a-f]{40}", value), "invalid commit or tree")
    return value


def positive(value):
    require(type(value) is int and 0 < value < 2 ** 63, "invalid GitHub identifier")
    return value


class LogRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        url = urlsplit(newurl)
        allowed = (".blob.core.windows.net", ".actions.githubusercontent.com")
        require(req.full_url.startswith(API + "/actions/jobs/") and req.full_url.endswith("/logs")
                and url.scheme == "https" and url.port in (None, 443)
                and not url.username and not url.password and (url.hostname or "").endswith(allowed),
                "unexpected GitHub redirect")
        # The signed log URL needs no headers from the API request.
        return Request(newurl, headers={"User-Agent": "price-admission-ci"})


def github(path):
    headers = {"Accept": "application/vnd.github+json", "User-Agent": "price-admission-ci",
               "X-GitHub-Api-Version": "2022-11-28"}
    req = Request(API + path, headers=headers)
    token = os.environ.get("GITHUB_TOKEN")
    if token:
        req.add_unredirected_header("Authorization", "Bearer " + token)
    with build_opener(LogRedirect()).open(req, timeout=30) as stream:
        payload = stream.read(8 * 1024 * 1024 + 1)
    require(len(payload) <= 8 * 1024 * 1024, "GitHub response too large")
    return payload.decode("utf-8") if path.endswith("/logs") else json.loads(payload)


def git(repo, *args):
    return subprocess.run(["git", "--no-replace-objects", "-C", str(repo), *args],
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                          check=True, timeout=30).stdout


def tree_for_policy(repo, candidate):
    def entries(commit):
        return git(repo, "ls-tree", "--full-tree", "-z", commit, "--", *POLICY_PATHS)
    require(entries(candidate) == entries(POLICY), "APP changed trusted CI policy files")
    return sha(git(repo, "rev-parse", candidate + "^{tree}").decode("ascii").strip())


def same_repo(obj):
    return obj["id"] == REPO_ID and obj["full_name"] == REPOSITORY


def check_run(run, workflow, run_id, pr):
    require(run["id"] == run_id and run["run_attempt"] == 1 and run["event"] == "pull_request"
            and (run["workflow_id"], run["name"], run["path"]) == workflow
            and same_repo(run["repository"]) and same_repo(run["head_repository"])
            and run["head_sha"] == pr["head"]["sha"] and run["head_branch"] == pr["head"]["ref"]
            and run["status"] == "completed" and run["conclusion"] == "success",
            "wrong or unsuccessful CI run")
    links = run["pull_requests"]
    # GitHub can clear this list after deletion of a merged head branch. The
    # tested merge ref in the scope metadata and guard checkout log is mandatory.
    require(isinstance(links, list) and len(links) <= 1, "ambiguous run PR")
    if links:
        linked = links[0]
        require(linked["number"] == pr["number"] and linked["id"] == pr["id"]
                and all(linked[key]["repo"]["id"] == REPO_ID
                        and linked[key]["sha"] == pr[key]["sha"]
                        and linked[key]["ref"] == pr[key]["ref"] for key in ("base", "head")),
                "CI run linked to another PR")


def required_job(page, run, name, required_steps):
    jobs = page["jobs"]
    require(page["total_count"] == len(jobs) and len({positive(j["id"]) for j in jobs}) == len(jobs)
            and all(j["run_id"] == run["id"] and j["run_attempt"] == 1
                    and j["head_sha"] == run["head_sha"] and j["workflow_name"] == run["name"]
                    and j["status"] == "completed" for j in jobs), "incomplete or mixed attempt jobs")
    matches = [j for j in jobs if j["name"] == name]
    require(len(matches) == 1 and matches[0]["conclusion"] == "success", f"missing successful {name}")
    steps = [s for s in matches[0]["steps"] if s["name"] in required_steps]
    require([s["name"] for s in steps] == required_steps
            and all(s["status"] == "completed" and s["conclusion"] == "success" for s in steps),
            f"required {name} step missing, duplicated or unsuccessful")
    return matches[0]["id"]


def check_guard_checkout(log, tested, pr_number):
    # This guard runs only the checkout action before its fixed grep command.
    # Read checkout output before any guard output or post-checkout activity.
    lines = [line.partition(" ")[2].rstrip("\r") for line in log.splitlines()]
    start = lines.index("##[group]Run actions/checkout@v4")
    end = lines.index("##[group]Run set -euo pipefail", start + 1)
    checkout = lines[start + 1:end]
    fetch = ("[command]/usr/bin/git -c protocol.version=2 fetch --no-tags --prune "
             f"--no-recurse-submodules --depth=1 origin +{tested}:refs/remotes/pull/{pr_number}/merge")
    command = "[command]/usr/bin/git log -1 --format=%H"
    require(checkout.count(fetch) == 1 and checkout.count(command) == 1, "guard checkout ref not proved")
    pos = checkout.index(command)
    require(pos > checkout.index(fetch) and checkout[pos + 1:pos + 2] == [tested],
            "guard tested another commit")


def resolve(repo, candidate, pr_number, regression_run_id, guard_run_id, *, get=github):
    sha(candidate)
    for identifier in (pr_number, regression_run_id, guard_run_id):
        positive(identifier)
    tree = tree_for_policy(repo, candidate)
    pr = get(f"/pulls/{pr_number}")
    require(pr["number"] == pr_number and pr["state"] == "closed" and pr["merged"] is True
            and pr["draft"] is False and pr["merge_commit_sha"] == candidate
            and pr["base"]["ref"] == "main" and same_repo(pr["base"]["repo"])
            and same_repo(pr["head"]["repo"]), "candidate is not the named merged APP PR")
    base, head = sha(pr["base"]["sha"]), sha(pr["head"]["sha"])
    release_parents = git(repo, "show", "-s", "--format=%P", candidate).decode("ascii").split()
    require(release_parents in ([base], [base, head]), "release first-parent or head differs")
    reg = get(f"/actions/runs/{regression_run_id}")
    guard = get(f"/actions/runs/{guard_run_id}")
    check_run(reg, REGRESSION, regression_run_id, pr)
    check_run(guard, GUARD, guard_run_id, pr)
    refs = reg["referenced_workflows"]
    require(len(refs) == 1 and guard["referenced_workflows"] == [], "unreviewed reusable CI workflow")
    tested = sha(refs[0]["sha"])
    require(refs[0]["path"] == f"{REPOSITORY}/{SCOPE}@{tested}"
            and refs[0]["ref"] == f"refs/pull/{pr_number}/merge", "wrong tested workflow ref")
    commit = get(f"/git/commits/{tested}")
    require(commit["sha"] == tested and [p["sha"] for p in commit["parents"]] == [base, head]
            and commit["tree"]["sha"] == tree, "release tree or tested merge parents differ")
    def jobs(run_id):
        return get(f"/actions/runs/{run_id}/attempts/1/jobs?per_page=100")
    regression_jobs = jobs(regression_run_id)
    required_job(regression_jobs, reg, "change-scope / scope",
                 ["Verify CI selection rules", "Select from the complete base and head diff"])
    required_job(regression_jobs, reg, "regression",
                 ["Require every gate", "Checkout release admission", "Respect ready release priority"])
    guard_job = required_job(jobs(guard_run_id), guard, "guard",
                             ["Run actions/checkout@v4", "Reject retired host references"])
    check_guard_checkout(get(f"/actions/jobs/{guard_job}/logs"), tested, pr_number)
    return dict(repository=REPOSITORY, repository_id=REPO_ID, candidate_sha=candidate, pr_number=pr_number,
                pr_base_sha=base, pr_head_sha=head, tested_merge_sha=tested, tree_sha=tree,
                regression_run_id=regression_run_id, regression_attempt=1, guard_run_id=guard_run_id,
                guard_attempt=1)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("repo", type=Path)
    parser.add_argument("candidate")
    for name in ("pr_number", "regression_run_id", "guard_run_id"):
        parser.add_argument(name, type=int)
    args = parser.parse_args()
    try:
        result = resolve(**vars(args))
    except (OSError, ValueError, TypeError, KeyError, IndexError, subprocess.SubprocessError) as error:
        # HTTP errors can contain a signed log URL.
        message = str(error) if type(error) is ValueError else type(error).__name__
        print("PRICE CI proof refused: " + message, file=sys.stderr)
        return 1
    print(json.dumps(result, sort_keys=True, separators=(",", ":")))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
