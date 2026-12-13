"""Exercise the checked-in sync shell with local Git repositories and a real file lock."""
import fcntl
import json
import os
from pathlib import Path
import select
import shutil
import subprocess
from tempfile import TemporaryDirectory
import textwrap
import unittest


ROOT = Path(__file__).resolve().parents[1]
BASE = "302ba66b5739e369a4df94471c8cfe9c054dd070"
PR1702_MAIN = "32155b9eb2c8606b61554951bfdc988d70bbcb39"
PR1692_MAIN = "cdde6f427f61bace3a5afbd943d2303f463d6531"
PR1692_INSTALLED = "e3e1a9bdf29dd0d7530fe6b3b393f1286834d092"
PR1721_MAIN = "3073195685c8d57808256af6836182262f25fead"
PR1818_MAIN = "33ea8a0e2cb5df0313c5580753106250df57637b"
PR1991_MAIN = "6aaeb068045b6135ffc21f53e92fa115b6939172"
PR1918_MAIN = "507c25cd1ac3232d7e451d3c72d0cfa46d4a13a1"
PR1919_MAIN = "59e30626a95fb2ec03a2bffa1c426d3211237b98"
PR1839_MAIN = "fda156b46a78994f54a1063dae81210a01ad85e1"
PR1839_INSTALLED = "5c227717c6906f874e11eb9d50f4a7c374798f7c"
PRODUCTION = "/var/www/anytoour/data/www/app.anytoour.ru"
JOURNAL = "/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl"
GIT = shutil.which("git")


def checked_git(repo, *args):
    return subprocess.check_output([GIT, "-C", str(repo), *args], text=True).strip()


class ProductionSync(unittest.TestCase):
    def setUp(self):
        self.temp = TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.tools = self.root / "tools"
        self.checkout = self.root / "checkout"
        self.private = self.root / "max-search-bot-private-logs"
        self.catalogue_lock = self.private / "hotel-catalogue-releases" / "operation.lock"
        self.journal = self.root / "journal"
        self.calls = self.root / "calls"
        self.bin = self.root / "bin"
        for directory in (self.tools, self.checkout, self.private, self.bin):
            directory.mkdir()
        self.journal.write_text("one original journal record\n")
        self.calls.touch()
        workflow = (ROOT / ".github/workflows/deploy.yml").read_text()
        step = workflow.split("      - name: Sync canonical production checkout\n", 1)[1].split("\n      - name:", 1)[0]
        self.assertIn("EXPECTED_CHECKOUT_SHA: ${{ steps.release_plan.outputs.expected_checkout_sha }}", step)
        self.assertIn("PREVIOUS_MAIN_SHA: ${{ github.event.before }}", step)
        shell = textwrap.dedent(step.split("        run: |\n", 1)[1])
        # Only absolute filesystem locations are redirected. All commands, predicates,
        # production SHAs and lock ordering are the actual workflow's shell.
        self.shell = shell.replace(PRODUCTION, str(self.checkout)).replace(
            "/tmp/max-search-production-", str(self.root / "uploaded-"))
        lock = (ROOT / "tools/deploy_monitor_lock.sh").read_text()
        self.assertIn(JOURNAL, lock)
        (self.tools / "deploy_monitor_lock.sh").write_text(lock.replace(JOURNAL, str(self.journal)))
        guard = "deploy_hotel_catalogue_guard.sh"
        (self.tools / guard).write_bytes((ROOT / "tools" / guard).read_bytes())
        fence = (ROOT / "tools/check_public_runtime_log_fence.sh").read_bytes()
        (self.tools / "check_public_runtime_log_fence.sh").write_bytes(fence)
        for name in ("run_deploy_sync.py", "deploy_locked_migrations.sh"):
            source = (ROOT / "tools" / name).read_text()
            (self.tools / name).write_text(source.replace("/usr/bin/php ", "php "))
        self.make_git_checkout()
        self.install_doubles()

    def make_git_checkout(self):
        checked_git(self.checkout, "init", "-q")
        user = ["-c", "user.name=Incident test", "-c", "user.email=incident@example.invalid"]
        (self.checkout / "version").write_text("original\n")
        for folder in ("config", "integrations", "migrations", "services", "tools"):
            dependency = self.checkout / folder / "dependency"
            dependency.parent.mkdir()
            dependency.write_text(folder)
        issuer = "tools/deploy_app_writer_state.py"
        (self.checkout / issuer).write_bytes((ROOT / issuer).read_bytes())
        checked_git(self.checkout, "add", ".")
        checked_git(self.checkout, *user, "commit", "-qm", "original fixture")
        self.original = checked_git(self.checkout, "rev-parse", "HEAD")
        (self.checkout / "version").write_text("successor\n")
        checked_git(self.checkout, "add", "version")
        checked_git(self.checkout, *user, "commit", "-qm", "successor fixture")
        self.successor = checked_git(self.checkout, "rev-parse", "HEAD")
        checked_git(self.checkout, "bundle", "create", str(self.root / "production-deploy.bundle"), "HEAD")
        checked_git(self.checkout, "reset", "--hard", self.original)
        self.pin_checkout(BASE)

    def pin_checkout(self, public_sha):
        # Represent the public predecessor ID using a local fixture object. No public
        # repository, credential, remote host, or actual application's files are used.
        checked_git(self.checkout, "update-ref", "refs/replace/" + public_sha, self.original)
        branch = checked_git(self.checkout, "symbolic-ref", "HEAD")
        (self.checkout / ".git" / branch).write_text(public_sha + "\n")
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), public_sha)
        self.assertEqual(checked_git(self.checkout, "status", "--porcelain"), "")

    def install_doubles(self):
        wrappers = {
            "curl": """
                [[ " $* " == *" -I "* && " $* " == *" -o /dev/null "* &&
                   "${@: -1}" == https://app.anytoour.ru/structured_events.log ]]
                count=$(grep -c '^http$' "$CALLS" || true)
                echo http >> "$CALLS"
                read -r -a statuses <<< "$HTTP_STATUS_SEQUENCE"
                code="${statuses[count]:-${statuses[-1]}}"
                case "$code" in
                    connect) exit 7 ;;
                    timeout) exit 28 ;;
                    tls) exit 60 ;;
                esac
                printf %s "$code"
            """,
            "scp": """
                echo scp >> "$CALLS"
                dst="${@: -1}"
                cp "${@: -2:1}" "${dst#*:}"
            """,
            "ssh": """
                [[ "${@: -1}" == bash\\ -c* ]]
                echo ssh >> "$CALLS"
                export LOCAL_REMOTE=1
                exec bash -c "${@: -1}"
            """,
            "git": """
                if [[ "${LOCAL_REMOTE:-}" == 1 ]]; then
                  # A distinct file descriptor cannot acquire this exclusive lock.
                  if flock --nonblock "$LOCAL_JOURNAL" true; then exit 78; fi
                  if [[ "$1" == reset ]] && flock --nonblock "$CATALOGUE_LOCK" true; then exit 79; fi
                  echo "locked git $*" >> "$CALLS"
                fi
                exec "$REAL_GIT" "$@"
            """,
            "php": """
                if flock --nonblock "$LOCAL_JOURNAL" true; then exit 78; fi
                if flock --nonblock "$CATALOGUE_LOCK" true; then exit 79; fi
                if [[ "$*" == "tools/conversation_db.php migration-status --require-clean" ]]; then
                    echo migration-status >> "$CALLS"
                    printf 'PENDING: 0\\nCHECKSUM_MISMATCH: 0\\n'
                    exit 0
                fi
                case "$*" in
                    tools/structured_runtime_log_smoke.php) echo smoke ;;
                    "tools/hotel_retirement_ops.php migrate083") echo migrate083 ;;
                    "tools/conversation_db.php migrate") echo migrate ;;
                    "tools/hotel_retirement_ops.php retire-old") echo retire-old ;;
                    *) exit 80 ;;
                esac >> "$CALLS"
            """,
        }
        for name, body in wrappers.items():
            path = self.bin / name
            path.write_text("#!/usr/bin/env bash\nset -euo pipefail\n" + textwrap.dedent(body))
            path.chmod(0o700)

    def options(self, before=BASE, planned=BASE, first="403", last="403", responses=None):
        env = dict(os.environ, PATH=str(self.bin) + ":" + os.environ["PATH"],
                   RUNNER_TEMP=str(self.root), DEPLOY_USER="local", DEPLOY_HOST="fixture",
                   PREVIOUS_MAIN_SHA=before, EXPECTED_CHECKOUT_SHA=planned, EXPECTED_SHA=self.successor,
                   HTTP_STATUS_SEQUENCE=" ".join(responses or [first, last]), CALLS=str(self.calls),
                   REAL_GIT=GIT, LOCAL_JOURNAL=str(self.journal), CATALOGUE_LOCK=str(self.catalogue_lock))
        return dict(args=["bash", "-c", self.shell], cwd=self.root, env=env, text=True,
                    stdout=subprocess.PIPE, stderr=subprocess.PIPE)

    def check_run(self, succeeds, **kwargs):
        # Each simulated workflow gets a fresh runner receipt.
        (self.root / "locked-migrations.receipt").unlink(missing_ok=True)
        p = subprocess.run(**self.options(**kwargs), timeout=8)
        self.assertEqual(p.returncode == 0, succeeds, p.stdout + p.stderr)
        calls = self.calls.read_text().splitlines()
        if succeeds:
            self.assertEqual(calls[-9:-3], ["http", "migrate083", "migrate", "retire-old",
                                             "migration-status", "locked git rev-parse HEAD"])
            self.assertIn(" ls-tree -rz --full-tree ", calls[-2])
            state = json.loads((self.private / "app-writer-state.json").read_text())
            self.assertEqual(state["app_sha"], self.successor)
            self.assertEqual(state["pending"], 0)
        return calls

    def test_both_allowed_statuses_and_complete_git_sync(self):
        calls = self.check_run(True, first="404", last="403")
        self.assertEqual(calls[:3], ["http", "scp", "ssh"])
        self.assertIn("smoke", calls)
        self.assertLess(calls.index("locked git rev-parse HEAD"),
                        next(i for i, c in enumerate(calls) if c.startswith("locked git fetch ")))
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.assertEqual((self.checkout / "version").read_text(), "successor\n")

    def test_wrong_physical_head_stops_before_fetch_and_reset(self):
        checked_git(self.checkout, "reset", "--hard", self.original)
        calls = self.check_run(False)
        self.assertEqual(calls, ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.original)

    def test_mismatched_or_missing_plan_and_bad_http_stop_before_upload(self):
        for before, planned, first, last, expected in (
                (BASE, "", "403", "403", []), (BASE, self.original, "403", "403", []),
                (self.original, BASE, "403", "403", []), ("", BASE, "403", "403", []),
                (BASE, BASE, "200", "403", ["http"]), (BASE, BASE, "500", "403", ["http"]),
                (BASE, BASE, "timeout", "timeout", ["http", "http"])):
            with self.subTest(before=before, planned=planned, first=first):
                self.calls.write_text("")
                self.assertEqual(self.check_run(False, before=before, planned=planned, first=first, last=last), expected)
                self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), BASE)

    def test_dirty_worktree_and_index_still_stop_before_fetch(self):
        (self.checkout / "version").write_text("local change\n")
        for staged in (False, True):
            with self.subTest(staged=staged):
                if staged:
                    checked_git(self.checkout, "add", "version")
                self.calls.write_text("")
                calls = self.check_run(False)
                self.assertIn("locked git diff --quiet", calls)
                self.assertFalse(any(c.startswith("locked git fetch ") for c in calls))
                self.assertEqual((self.checkout / "version").read_text(), "local change\n")
                self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), BASE)

    def test_ordinary_full_sync_uses_only_its_existing_post_install_head(self):
        checked_git(self.checkout, "reset", "--hard", self.original)
        calls = self.check_run(True, before=self.original, planned="", first="404")
        self.assertEqual(calls[:2], ["scp", "ssh"])
        self.assertEqual(calls.count("http"), 1)
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_both_transient_http_timeouts_recover_without_repeating_sync(self):
        self.pin_checkout(PR1702_MAIN)
        calls = self.check_run(True, before=PR1702_MAIN, planned=PR1702_MAIN,
                               responses=["timeout", "403", "timeout", "404"])
        self.assertEqual(calls[:4], ["http", "http", "scp", "ssh"])
        migrations = calls.index("migrate083")
        self.assertEqual(calls[migrations - 2:migrations], ["http", "http"])
        self.assertEqual(calls.count("scp"), 1)
        self.assertEqual(calls.count("ssh"), 1)
        self.assertEqual(sum(c.startswith("locked git reset --hard ") for c in calls), 1)
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_connection_failure_after_checkout_retries_only_the_public_probe(self):
        calls = self.check_run(True, before=self.original, planned="", responses=["connect", "403"])
        migrations = calls.index("migrate083")
        self.assertEqual(calls[migrations - 2:migrations], ["http", "http"])
        self.assertEqual(calls.count("scp"), 1)
        self.assertEqual(calls.count("ssh"), 1)
        self.assertEqual(sum(c.startswith("locked git reset --hard ") for c in calls), 1)
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_public_probe_rejects_exhausted_connections_and_unsafe_responses(self):
        for replies, exit_code, attempts in (
                (["connect", "connect", "403"], 7, 2),
                (["connect", "200", "403"], 1, 2),
                (["302", "403"], 1, 1),
                (["tls", "403"], 60, 1)):
            with self.subTest(replies=replies):
                self.calls.write_text("")
                options = self.options(responses=replies)
                options["args"] = ["bash", str(self.tools / "check_public_runtime_log_fence.sh"),
                                   "structured_events.log"]
                result = subprocess.run(**options, timeout=8)
                self.assertEqual(result.returncode, exit_code, result.stderr)
                self.assertEqual(self.calls.read_text().splitlines(), ["http"] * attempts)

    def test_pr1702_requires_public_containment_then_exact_physical_checkout_under_lock(self):
        self.pin_checkout(PR1702_MAIN)
        for status in ("200", "500", "timeout"):
            self.calls.write_text("")
            expected = ["http", "http"] if status == "timeout" else ["http"]
            self.assertEqual(self.check_run(False, before=PR1702_MAIN, planned=PR1702_MAIN,
                                            first=status, last=status), expected)
        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1702_MAIN, planned=BASE), [])
        self.calls.write_text("")
        calls = self.check_run(True, before=PR1702_MAIN, planned=PR1702_MAIN)
        self.assertEqual(calls[:4], ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1702_MAIN, planned=PR1702_MAIN),
                         ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_pr1704_requires_prior_checkout_and_never_retries_writes(self):
        current_main = "c3307bb811aefaa964c78f855b4d5e405fd606fb"
        for expected in ("", current_main, BASE):
            with self.subTest(expected=expected):
                self.assertEqual(self.check_run(False, before=current_main, planned=expected), [])
        self.pin_checkout(PR1702_MAIN)
        self.assertEqual(self.check_run(False, before=current_main, planned=PR1702_MAIN,
                                        responses=["timeout", "timeout"]), ["http", "http"])
        self.calls.write_text("")
        calls = self.check_run(True, before=current_main, planned=PR1702_MAIN,
                               responses=["timeout", "403", "404"])
        self.assertEqual(calls[:5], ["http", "http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(calls.count("scp"), 1)
        self.assertEqual(calls.count("ssh"), 1)
        self.assertEqual(sum(c.startswith("locked git reset --hard ") for c in calls), 1)
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.calls.write_text("")
        calls = self.check_run(False, before=current_main, planned=PR1702_MAIN)
        self.assertEqual(calls, ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_pr1721_requires_working_https_and_the_partial_checkout(self):
        self.pin_checkout(PR1721_MAIN)
        self.assertEqual(self.check_run(False, before=PR1721_MAIN, planned=""), [])
        self.assertEqual(self.check_run(False, before=PR1721_MAIN, planned=PR1721_MAIN,
                                        responses=["timeout", "timeout"]), ["http", "http"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), PR1721_MAIN)

        self.calls.write_text("")
        calls = self.check_run(True, before=PR1721_MAIN, planned=PR1721_MAIN)
        self.assertEqual(calls[:4], ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(sum(c.startswith("locked git reset --hard ") for c in calls), 1)
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1721_MAIN, planned=PR1721_MAIN),
                         ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_pr1991_checks_plan_public_response_and_locked_checkout(self):
        self.pin_checkout(PR1991_MAIN)
        for before, planned in ((PR1991_MAIN, ""), (PR1991_MAIN, PR1721_MAIN),
                                (PR1721_MAIN, PR1991_MAIN)):
            with self.subTest(before=before, planned=planned):
                self.assertEqual(self.check_run(False, before=before, planned=planned), [])
        self.assertEqual(self.check_run(False, before=PR1991_MAIN, planned=PR1991_MAIN,
                                        responses=["200"]), ["http"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), PR1991_MAIN)
        self.calls.write_text("")
        calls = self.check_run(True, before=PR1991_MAIN, planned=PR1991_MAIN)
        self.assertEqual(calls[:4], ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1991_MAIN, planned=PR1991_MAIN),
                         ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_pr1918_checks_plan_public_response_and_locked_checkout(self):
        self.pin_checkout(PR1918_MAIN)
        for before, planned in ((PR1918_MAIN, ""), (PR1918_MAIN, PR1721_MAIN),
                                (PR1721_MAIN, PR1918_MAIN)):
            with self.subTest(before=before, planned=planned):
                self.assertEqual(self.check_run(False, before=before, planned=planned), [])
        self.assertEqual(self.check_run(False, before=PR1918_MAIN, planned=PR1918_MAIN,
                                        responses=["200"]), ["http"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), PR1918_MAIN)
        self.calls.write_text("")
        calls = self.check_run(True, before=PR1918_MAIN, planned=PR1918_MAIN)
        self.assertEqual(calls[:4], ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1918_MAIN, planned=PR1918_MAIN),
                         ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_pr1919_unstarted_successor_checks_the_installed_pr1918(self):
        self.pin_checkout(PR1918_MAIN)
        for planned in ("", PR1919_MAIN):
            with self.subTest(planned=planned):
                self.assertEqual(self.check_run(False, before=PR1919_MAIN, planned=planned), [])
        self.assertEqual(self.check_run(False, before=PR1919_MAIN, planned=PR1918_MAIN,
                                        responses=["200"]), ["http"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), PR1918_MAIN)
        self.calls.write_text("")
        calls = self.check_run(True, before=PR1919_MAIN, planned=PR1918_MAIN)
        self.assertEqual(calls[:4], ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1919_MAIN, planned=PR1918_MAIN),
                         ["http", "scp", "ssh", "locked git rev-parse HEAD"])

    def test_pr1818_checks_plan_public_response_and_locked_checkout(self):
        self.pin_checkout(PR1818_MAIN)
        for before, planned in ((PR1818_MAIN, ""), (PR1818_MAIN, PR1721_MAIN),
                                (PR1721_MAIN, PR1818_MAIN)):
            with self.subTest(before=before, planned=planned):
                self.assertEqual(self.check_run(False, before=before, planned=planned), [])
        self.assertEqual(self.check_run(False, before=PR1818_MAIN, planned=PR1818_MAIN,
                                        responses=["200"]), ["http"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), PR1818_MAIN)
        self.calls.write_text("")
        calls = self.check_run(True, before=PR1818_MAIN, planned=PR1818_MAIN)
        self.assertEqual(calls[:4], ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1818_MAIN, planned=PR1818_MAIN),
                         ["http", "scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_pr1692_sync_from_accepted_checkout(self):
        self.pin_checkout(PR1692_INSTALLED)
        calls = self.check_run(True, before=PR1692_MAIN, planned=PR1692_INSTALLED)
        self.assertEqual(calls[:3], ["scp", "ssh", "locked git rev-parse HEAD"])
        self.assertTrue(any(c.startswith("locked git fetch ") for c in calls))
        self.assertTrue(any(c.startswith("locked git reset --hard ") for c in calls))
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
        self.assertEqual((self.checkout / "version").read_text(), "successor\n")

    def test_pr1692_rejects_changed_physical_checkout_under_lock(self):
        self.pin_checkout(PR1692_MAIN)
        calls = self.check_run(False, before=PR1692_MAIN, planned=PR1692_INSTALLED)
        self.assertEqual(calls, ["scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), PR1692_MAIN)
        self.assertEqual((self.checkout / "version").read_text(), "original\n")

    def test_pr1692_rejects_mismatched_plan_before_upload(self):
        for before, planned in ((PR1692_MAIN, ""), (PR1692_MAIN, PR1692_MAIN),
                                (PR1692_MAIN, BASE), (BASE, PR1692_INSTALLED),
                                ("", PR1692_INSTALLED), (self.original, PR1692_INSTALLED)):
            with self.subTest(before=before, planned=planned):
                self.calls.write_text("")
                self.assertEqual(self.check_run(False, before=before, planned=planned), [])
                self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), BASE)

    def test_pr1839_exact_main_and_installed_checkout(self):
        for before, planned in ((PR1839_MAIN, ""), (PR1839_MAIN, PR1839_MAIN),
                                (BASE, PR1839_INSTALLED)):
            with self.subTest(before=before, planned=planned):
                self.calls.write_text("")
                self.assertEqual(self.check_run(False, before=before, planned=planned), [])
                self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), BASE)

        self.pin_checkout(PR1839_MAIN)
        self.calls.write_text("")
        self.assertEqual(self.check_run(False, before=PR1839_MAIN, planned=PR1839_INSTALLED),
                         ["scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), PR1839_MAIN)

        self.pin_checkout(PR1839_INSTALLED)
        self.calls.write_text("")
        calls = self.check_run(True, before=PR1839_MAIN, planned=PR1839_INSTALLED)
        self.assertEqual(calls[:3], ["scp", "ssh", "locked git rev-parse HEAD"])
        self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)

    def test_live_lock_blocks_work_until_prior_writer_releases_it(self):
        with self.journal.open("r") as prior_owner:
            fcntl.flock(prior_owner, fcntl.LOCK_EX)
            child = subprocess.Popen(**self.options())
            try:
                readable, _, _ = select.select([child.stdout], [], [], 6)
                self.assertTrue(readable, "runner did not reach the journal lock")
                self.assertTrue(child.stdout.readline().startswith("monitor_journal_lock=waiting"))
                self.assertEqual(self.calls.read_text().splitlines(), ["http", "scp", "ssh"])
                self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), BASE)
                fcntl.flock(prior_owner, fcntl.LOCK_UN)
                output, error = child.communicate(timeout=8)
                self.assertEqual(child.returncode, 0, output + error)
                self.assertEqual(checked_git(self.checkout, "rev-parse", "HEAD"), self.successor)
            finally:
                if child.poll() is None:
                    child.kill()
                    child.communicate()


if __name__ == "__main__":
    unittest.main(verbosity=2)
