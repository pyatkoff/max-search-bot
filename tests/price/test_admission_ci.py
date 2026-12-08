import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch


spec = importlib.util.spec_from_file_location(
    "price_admission_ci", Path(__file__).resolve().parents[2] / "tools/price_admission_ci.py")
ci = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ci)


class CIProvenanceTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.repo = Path(temp.name)
        self.git("init", "-q")
        self.git("config", "user.name", "Test")
        self.git("config", "user.email", "test@example.invalid")
        source = self.repo / ci.SCOPE
        source.parent.mkdir(parents=True)
        source.write_text("trusted policy")
        self.base = self.commit("base")
        (self.repo / "unrelated-channel-data").write_text("candidate content")
        self.candidate = self.commit("squashed release")
        self.tree = self.git("rev-parse", "HEAD^{tree}")
        self.tested = "d" * 40
        self.head = "e" * 40
        trust = patch.object(ci, "POLICY", self.base)
        trust.start()
        self.addCleanup(trust.stop)
        repo = dict(id=ci.REPO_ID, full_name=ci.REPOSITORY)
        self.pr = dict(number=11, id=91, state="closed", merged=True, draft=False,
                       merge_commit_sha=self.candidate,
                       base=dict(sha=self.base, ref="main", repo=repo),
                       head=dict(sha=self.head, ref="feature", repo=repo))
        self.reg = self.run_info(21, ci.REGRESSION)
        self.guard = self.run_info(22, ci.GUARD)
        self.reg["referenced_workflows"] = [
            dict(path=f"{ci.REPOSITORY}/{ci.SCOPE}@{self.tested}", sha=self.tested, ref="refs/pull/11/merge")]
        self.synthetic = dict(sha=self.tested, parents=[dict(sha=self.base), dict(sha=self.head)],
                              tree=dict(sha=self.tree))
        self.reg_jobs = dict(total_count=2, jobs=[
            self.job(self.reg, 31, "regression", ["Require every gate", "Checkout release admission",
                                                  "Respect ready release priority"]),
            self.job(self.reg, 32, "change-scope / scope",
                     ["Verify CI selection rules", "Select from the complete base and head diff"]),
        ])
        self.guard_jobs = dict(total_count=1, jobs=[self.job(
            self.guard, 33, "guard", ["Run actions/checkout@v4", "Reject retired host references"])])
        log = "\n".join("2026-12-01T00:00:00Z " + line for line in [
            "##[group]Run actions/checkout@v4",
            "[command]/usr/bin/git -c protocol.version=2 fetch --no-tags --prune --no-recurse-submodules "
            f"--depth=1 origin +{self.tested}:refs/remotes/pull/11/merge",
            "[command]/usr/bin/git log -1 --format=%H", self.tested, "##[group]Run set -euo pipefail",
        ])
        self.responses = {
            "/pulls/11": self.pr, "/actions/runs/21": self.reg, "/actions/runs/22": self.guard,
            "/git/commits/" + self.tested: self.synthetic,
            "/actions/runs/21/attempts/1/jobs?per_page=100": self.reg_jobs,
            "/actions/runs/22/attempts/1/jobs?per_page=100": self.guard_jobs,
            "/actions/jobs/33/logs": log,
        }

    def git(self, *args):
        return subprocess.check_output(["git", "-C", str(self.repo), *args], text=True).strip()

    def commit(self, message):
        self.git("add", ".")
        self.git("commit", "-qm", message)
        return self.git("rev-parse", "HEAD")

    def run_info(self, identifier, workflow):
        workflow_id, name, path = workflow
        return dict(id=identifier, run_attempt=1, event="pull_request", workflow_id=workflow_id,
                    name=name, path=path, repository=self.pr["base"]["repo"], head_repository=self.pr["head"]["repo"],
                    head_sha=self.head, head_branch="feature", status="completed", conclusion="success",
                    pull_requests=[], referenced_workflows=[])

    def job(self, run, identifier, name, steps):
        return dict(id=identifier, run_id=run["id"], run_attempt=1, head_sha=self.head, workflow_name=run["name"],
                    status="completed", name=name, conclusion="success",
                    steps=[dict(name=s, status="completed", conclusion="success") for s in steps])

    def resolve(self):
        return ci.resolve(self.repo, self.candidate, 11, 21, 22, get=self.responses.__getitem__)

    def test_merged_release_with_deleted_head_ref(self):
        result = self.resolve()
        self.assertEqual((result["pr_number"], result["candidate_sha"], result["tested_merge_sha"],
                          result["tree_sha"], result["guard_run_id"]),
                         (11, self.candidate, self.tested, self.tree, 22))

    def test_ambiguous_scope_or_failed_attempt_and_cross_pr_evidence(self):
        cases = [(self.reg, "conclusion", "failure"), (self.guard, "run_attempt", 2),
                 (self.reg, "workflow_id", self.guard["workflow_id"]),
                 (self.pr, "merged", False), (self.pr, "merge_commit_sha", self.head),
                 (self.guard, "head_repository", dict(id=0, full_name=ci.REPOSITORY)),
                 (self.guard, "pull_requests", [dict(number=99)]),
                 (self.synthetic, "parents", [dict(sha=self.head), dict(sha=self.base)]),
                 (self.synthetic, "tree", dict(sha=self.head)),
                 (self.reg, "referenced_workflows", self.reg["referenced_workflows"] * 2),
                 (self.reg_jobs, "total_count", 3),
                 (self.reg_jobs, "jobs", [self.reg_jobs["jobs"][0]] * 2),
                 (self.guard_jobs["jobs"][0]["steps"][-1], "conclusion", "skipped"),
                 (self.guard_jobs["jobs"][0], "run_attempt", 2)]
        for target, key, changed in cases:
            with self.subTest(key=key, changed=changed), patch.dict(target, {key: changed}):
                with self.assertRaises(ValueError):
                    self.resolve()

    def test_guard_output_cannot_substitute_for_its_checkout(self):
        key = "/actions/jobs/33/logs"
        original = self.responses[key]
        for wrong in [original.replace("/11/merge", "/34/merge"), original.replace(self.tested, self.head),
                      original.replace("/11/merge", "/34/merge") + "\n" + original]:
            with self.subTest(), patch.dict(self.responses, {key: wrong}):
                with self.assertRaises(ValueError):
                    self.resolve()

    def test_changed_guard_and_module_shadowing_are_refused_before_network(self):
        guard = self.repo / ci.GUARD[2]
        guard.write_text("impostor")
        with self.assertRaisesRegex(ValueError, "policy files"):
            ci.tree_for_policy(self.repo, self.commit("replace guard"))
        self.git("reset", "--hard", self.candidate)
        shadow = self.repo / "tools/release_priority"
        shadow.parent.mkdir()
        shadow.write_text("shadow")
        with self.assertRaisesRegex(ValueError, "policy files"):
            ci.tree_for_policy(self.repo, self.commit("shadow JS module"))


if __name__ == "__main__":
    unittest.main()
